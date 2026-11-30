<?php
/**
 * One-off: file existing non-spend debits under Transfer, by the same rules new
 * rows get at import (utils/nonSpendRules.php):
 *
 * - card-EMI conversions and principal instalments on credit-card accounts
 *   (any source except real-time SMS/alerts, which never carry them);
 * - payment reminders, but only when the real debit was also recorded (same
 *   amount, same user, within 3 days after). A reminder with no real debit
 *   beside it is the only record of that payment, so it stays as spending.
 *
 * Dry run by default; --apply writes, after saving an undo file of
 * "id,old_category_id" lines in the home directory (never the web root).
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
               ba.account_type, c.name AS category_name
        FROM transactions t
        JOIN categories c ON c.id = t.category_id
        JOIN bank_accounts ba ON ba.id = t.account_id
        WHERE t.deleted_at IS NULL AND t.transaction_type = 'debit' AND c.type != 'transfer'";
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
    if ($reason === 'payment_reminder') {
        // The real debit: same amount within 3 days after, and not itself a reminder.
        $candidates = $db->fetchAll(
            "SELECT t.id, t.merchant, t.description FROM transactions t JOIN categories c ON c.id = t.category_id
             WHERE t.user_id = ? AND t.id != ? AND t.deleted_at IS NULL AND t.transaction_type = 'debit'
               AND c.type != 'transfer' AND ABS(t.amount - ?) < 0.01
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
    }
    $r['reason'] = $reason;
    $changes[] = $r;
}

$total = 0.0;
foreach ($changes as $c) {
    $total += (float)$c['amount'];
    printf("%-18s #%-5d %s %10.2f  %-16s %-40s %s\n", $c['reason'], $c['id'], substr($c['transaction_date'], 0, 10), $c['amount'],
        $c['category_name'], mb_substr($c['merchant'], 0, 40), isset($c['twin_id']) ? "(real debit #{$c['twin_id']})" : '');
}
printf("\n%d rows, %.2f total -> Transfer\n", count($changes), $total);
foreach ($keptReminders as $k) {
    printf("kept (only record of the payment) #%d %s %.2f %s\n", $k['id'], substr($k['transaction_date'], 0, 10), $k['amount'], $k['merchant']);
}

if (!$apply) {
    echo "\nDry run. Re-run with --apply to write.\n";
    exit(0);
}

$undoFile = (getenv('HOME') ?: sys_get_temp_dir()) . '/backfill_non_spend_undo_' . date('Ymd_His') . '.csv';
file_put_contents($undoFile, implode("\n", array_map(fn($c) => $c['id'] . ',' . $c['category_id'], $changes)) . "\n");
foreach ($changes as $c) {
    $db->execute("UPDATE transactions SET category_id = ? WHERE id = ? AND user_id = ?",
        [NonSpendRules::TRANSFER_CATEGORY_ID, $c['id'], $c['user_id']]);
}
echo "\nApplied. Undo file: {$undoFile}\n";
