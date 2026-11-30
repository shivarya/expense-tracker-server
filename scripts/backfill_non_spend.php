<?php
/**
 * One-off: apply the import-time rules of utils/nonSpendRules.php to rows
 * already stored.
 *
 * - Card-EMI conversions and principal instalments on credit-card accounts
 *   (any source except real-time SMS/alerts, which never carry them) are
 *   re-filed under Transfer.
 * - Payment reminders are deleted (soft, like the app's delete), but only when
 *   the real debit was also recorded: same amount, same user, within 3 days
 *   after. A reminder with no real debit beside it is the only record of that
 *   payment, so it stays.
 *
 * Dry run by default. --apply writes, after saving an undo file of
 * "id,old_category_id,action" lines in the home directory (never the web root).
 *
 *   php scripts/backfill_non_spend.php [--user=1] [--apply]
 */

chdir(__DIR__ . '/..');
require 'config/config.php';
require_once 'config/database.php';
require_once 'utils/nonSpendRules.php';

$apply = in_array('--apply', $argv, true);
$userFilter = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--user=')) {
        $userFilter = (int)substr($arg, 7);
    }
}

$db = getDB();
$params = [];
$sql = "SELECT t.id, t.user_id, t.transaction_date, t.amount, t.category_id, t.merchant, t.description, t.source,
               ba.account_type, c.name AS category_name, c.type AS category_type
        FROM transactions t
        JOIN categories c ON c.id = t.category_id
        JOIN bank_accounts ba ON ba.id = t.account_id
        WHERE t.deleted_at IS NULL AND t.transaction_type = 'debit'";
if ($userFilter !== null) {
    $sql .= " AND t.user_id = ?";
    $params[] = $userFilter;
}
$rows = $db->fetchAll($sql . " ORDER BY t.transaction_date", $params);

$realTimeSources = ['sms', 'email', 'app_notification', 'upi_intent', 'manual'];
$changes = [];
$keptReminders = [];
foreach ($rows as $r) {
    $merchant = (string)$r['merchant'];
    $description = (string)$r['description'];
    $fromCardStatement = $r['account_type'] === 'credit_card' && !in_array($r['source'], $realTimeSources, true);
    $reason = NonSpendRules::reason($merchant, $description, 'debit', $fromCardStatement);
    if ($reason === null) {
        continue;
    }
    if ($reason === 'card_emi_principal') {
        if ($r['category_type'] === 'transfer') {
            continue; // already filed
        }
        $r['action'] = 'transfer';
    } else {
        // The real debit: same amount within 3 days after, not itself a reminder.
        $candidates = $db->fetchAll(
            "SELECT t.id, t.merchant, t.description FROM transactions t
             WHERE t.user_id = ? AND t.id != ? AND t.deleted_at IS NULL AND t.transaction_type = 'debit'
               AND ABS(t.amount - ?) < 0.01
               AND t.transaction_date >= ? AND t.transaction_date < ? + INTERVAL 4 DAY
             ORDER BY t.transaction_date",
            [$r['user_id'], $r['id'], $r['amount'], substr($r['transaction_date'], 0, 10), substr($r['transaction_date'], 0, 10)]
        ) ?: [];
        $twin = null;
        foreach ($candidates as $candidate) {
            if (!NonSpendRules::isPaymentReminder((string)$candidate['merchant'], (string)$candidate['description'])) {
                $twin = $candidate;
                break;
            }
        }
        if ($twin === null) {
            $keptReminders[] = $r;
            continue;
        }
        $r['twin_id'] = $twin['id'];
        $r['action'] = 'delete';
    }
    $r['reason'] = $reason;
    $changes[] = $r;
}

$totals = ['transfer' => 0.0, 'delete' => 0.0];
$counts = ['transfer' => 0, 'delete' => 0];
foreach ($changes as $c) {
    $totals[$c['action']] += (float)$c['amount'];
    $counts[$c['action']]++;
    printf("%-8s #%-5d %s %10.2f  %-16s %-40s %s\n", $c['action'], $c['id'], substr($c['transaction_date'], 0, 10), $c['amount'],
        $c['category_name'], mb_substr($c['merchant'], 0, 40), isset($c['twin_id']) ? "(real debit #{$c['twin_id']})" : '');
}
printf("\n%d rows (%.2f) -> Transfer, %d reminders (%.2f) -> deleted\n",
    $counts['transfer'], $totals['transfer'], $counts['delete'], $totals['delete']);
foreach ($keptReminders as $k) {
    printf("kept (only record of the payment) #%d %s %.2f %s\n", $k['id'], substr($k['transaction_date'], 0, 10), $k['amount'], $k['merchant']);
}

if (!$apply) {
    echo "\nDry run. Re-run with --apply to write.\n";
    exit(0);
}

$undoFile = (getenv('HOME') ?: sys_get_temp_dir()) . '/backfill_non_spend_undo_' . date('Ymd_His') . '.csv';
file_put_contents($undoFile, implode("\n", array_map(fn($c) => "{$c['id']},{$c['category_id']},{$c['action']}", $changes)) . "\n");
foreach ($changes as $c) {
    if ($c['action'] === 'transfer') {
        $db->execute("UPDATE transactions SET category_id = ? WHERE id = ? AND user_id = ?",
            [NonSpendRules::TRANSFER_CATEGORY_ID, $c['id'], $c['user_id']]);
        continue;
    }
    // Same as the app's delete: the row and anything hung on it.
    $db->execute("UPDATE transactions SET deleted_at = NOW() WHERE id = ? AND user_id = ? AND deleted_at IS NULL",
        [$c['id'], $c['user_id']]);
    $db->execute("UPDATE transaction_splits SET deleted_at = NOW() WHERE user_id = ? AND parent_transaction_id = ? AND deleted_at IS NULL",
        [$c['user_id'], $c['id']]);
    $db->execute("UPDATE transaction_refund_allocations SET deleted_at = NOW()
                  WHERE user_id = ? AND deleted_at IS NULL AND (refund_transaction_id = ? OR expense_transaction_id = ?)",
        [$c['user_id'], $c['id'], $c['id']]);
}
echo "\nApplied. Undo file: {$undoFile}\n";
