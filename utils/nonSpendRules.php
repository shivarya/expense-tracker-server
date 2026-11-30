<?php
/**
 * Debits that are not spending of their own, so each rupee counts once.
 *
 * - Payment reminders: "Upcoming EMI installment scheduled via NACH". The bank
 *   sends the real debit a day later, so recording the reminder too counted the
 *   loan EMI twice. The SMS/alert paths don't store them at all
 *   (SMSParserController::isPaymentReminder); anywhere else they are a Transfer.
 * - Card EMI principal (filed under Transfer, which every spend total leaves out
 *   and the transaction list hides by default): when a card purchase is converted to EMI, the purchase is
 *   already recorded in full, so the statement's conversion line and each monthly
 *   principal instalment ("Principal Amount Amortization - <2/6>…") repeat it.
 *   Interest, GST and processing fees are new costs and stay as spending.
 *
 * Pure functions on merchant + description text (the raw SMS isn't stored).
 * Checks: php scripts/check_non_spend_rules.php
 */
final class NonSpendRules
{
    public const TRANSFER_CATEGORY_ID = 17;

    /** A debit SMS or alert announcing a payment that hasn't happened yet. */
    public static function isPaymentReminder(string $merchant, string $description): bool
    {
        $text = self::text($merchant, $description);
        if (!preg_match('/\b(upcoming|scheduled|will be (auto[- ]?)?debited|to be debited|due (on|by)|pre[- ]?debit|reminder)\b/', $text)) {
            return false;
        }
        // "…scheduled payment has been debited" is the real debit.
        return !preg_match('/\b(has been|have been|was|is|got|successfully)\s+(auto[- ]?)?debited\b/', $text);
    }

    /**
     * A credit-card statement line that repeats an EMI purchase already recorded:
     * the conversion itself or a principal instalment. Interest, taxes and fees
     * on the EMI are not matched. Card statements only: a bank-account line
     * reading "loan EMI instalment" is a real loan payment.
     */
    public static function isCardEmiPrincipal(string $merchant, string $description): bool
    {
        $text = self::text($merchant, $description);
        if (preg_match('/\b(interest|gst|igst|cgst|sgst|tax|fee|fees|charges?|processing)\b/', $text)) {
            return false;
        }
        $emiContext = preg_match('/(amorti[sz]ation|\bemi\b|instal+ments?\b)/', $text) === 1;
        $principalLike = preg_match('/(principal|amorti[sz]ation|instal+ments?\b|conver(ted|sion))/', $text) === 1;
        return $emiContext && $principalLike;
    }

    /**
     * A credit on a card that is the bill being paid ("Credit card bill payment
     * received via BBPS"), not money back on a purchase. Its paying debit is
     * already a Transfer, and it is not income.
     */
    public static function isCardBillPaymentCredit(string $merchant, string $description): bool
    {
        $text = self::text($merchant, $description);
        if (preg_match('/\b(refund|refunded|cashback|reversal|reversed|chargeback)\b/', $text)) {
            return false;
        }
        return preg_match('/(credit card bill|credit card payment|card bill payment|towards (your )?credit card|cc bill payment|card bill|payment received (on|towards))/', $text) === 1;
    }

    /** Why a row should be filed as Transfer, or null when it is real spending or income. */
    public static function reason(string $merchant, string $description, string $transactionType, bool $fromCardStatement): ?string
    {
        $type = strtolower($transactionType);
        if ($type === 'credit') {
            return $fromCardStatement && self::isCardBillPaymentCredit($merchant, $description) ? 'card_bill_payment' : null;
        }
        if ($type !== 'debit') {
            return null;
        }
        if (self::isPaymentReminder($merchant, $description)) {
            return 'payment_reminder';
        }
        if ($fromCardStatement && self::isCardEmiPrincipal($merchant, $description)) {
            return 'card_emi_principal';
        }
        return null;
    }

    private static function text(string $merchant, string $description): string
    {
        return strtolower(trim($merchant . ' ' . $description));
    }
}
