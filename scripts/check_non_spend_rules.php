<?php
/**
 * Assertion checks for utils/nonSpendRules.php — pure logic, no MySQL. The
 * samples follow the wording banks, card statements and the AI parser use;
 * merchants are made up.
 *
 *   php scripts/check_non_spend_rules.php
 */

require_once __DIR__ . '/../utils/nonSpendRules.php';

$failures = 0;
function check(string $label, bool $ok): void
{
    global $failures;
    if (!$ok) {
        $failures++;
    }
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
}

$reminder = fn($m, $d) => NonSpendRules::reason($m, $d, 'debit', false) === 'payment_reminder';
$cardPrincipal = fn($m, $d) => NonSpendRules::reason($m, $d, 'debit', true) === 'card_emi_principal';
$spend = fn($m, $d, $card = false) => NonSpendRules::reason($m, $d, 'debit', $card) === null;

// --- Payment reminders (SMS) --------------------------------------------------
check('upcoming EMI via NACH', $reminder('Bank Loan', 'Upcoming EMI installment scheduled via NACH from bank account'));
check('scheduled loan installment', $reminder('Bank Loan', 'Scheduled loan installment NACH debit from bank account'));
check('loan EMI scheduled', $reminder('Bank Loan', 'Loan EMI scheduled via NACH from bank account'));
check('will be debited', $reminder('Bank', 'EMI of Rs 5000 will be debited from your account on 05-12'));
check('pre-debit notice', $reminder('Bank', 'Pre-debit notification for autopay mandate'));
check('real NACH debit is spend', $spend('Nach', 'NACH debit from bank account'));
check('real ACH debit is spend', $spend('Bank', 'ACH debit from bank account for EMI/loan payment'));
check('real loan EMI debited is spend', $spend('Bank Ltd', 'Loan EMI debited via ACH from bank account'));
check('scheduled payment that was debited is spend', $spend('Streaming Service', 'Scheduled autopay payment has been debited'));
check('ordinary UPI payment is spend', $spend('Corner Cafe', 'UPI payment to Corner Cafe using credit card'));
check('credits are never reminders', NonSpendRules::reason('Bank', 'Upcoming credit scheduled', 'credit', false) === null);

// --- Card EMI principal (card statements) ------------------------------------
check('merchant EMI conversion', $cardPrincipal('Merchant EMI conversion', 'Purchase amount converted to 6-month merchant EMI'));
check('merchant EMI instalment', $cardPrincipal('Merchant EMI instalment', '1st of 6 merchant EMI instalments'));
check('principal amount amortization', $cardPrincipal('Principal Amount Amortization - <2/6>SAMPLE AIRLINE LTD', 'Principal Amount Amortization - <2/6>SAMPLE AIRLINE LTD'));
check('shop EMI principal', $cardPrincipal('Online Shop EMI Principal', 'Principal amortization for Online Shop EMI (installment 6/6)'));
check('EMI principal amortization', $cardPrincipal('Online Shop', 'EMI principal amortization (2/3) - Online Shop purchase'));
check('principal EMI for a travel booking', $cardPrincipal('Travel Portal', 'Principal EMI for Travel Portal purchase'));
check('principal component of furniture EMI', $cardPrincipal('Furniture Store', 'Principal component of furniture EMI payment'));
check('EMI interest stays spend', $spend('Interest Amount Amortization - <2/6>SAMPLE AIRLINE LTD', 'Interest Amount Amortization - <2/6>SAMPLE AIRLINE LTD', true));
check('shop EMI interest stays spend', $spend('Online Shop EMI Interest', 'Interest amortization for Online Shop EMI (installment 6/6)', true));
check('GST on EMI stays spend', $spend('Goods & Services Tax', 'GST charged on EMI or fees', true));
check('IGST on EMI interest stays spend', $spend('IGST charge', 'IGST @18% on EMI interest', true));
check('EMI processing fee stays spend', $spend('EMI processing fee', 'Processing fee for 6-month merchant EMI', true));
check('card purchase stays spend', $spend('Electronics Store', 'Card purchase at ELECTRONICS STORE on credit card', true));
check('insurance premium stays spend', $spend('Health Insurer', 'Health insurance premium payment', true));
check('card EMI rule off outside card statements', $spend('Bank', 'Loan installment debited for home loan', false));

// --- Card bill payment arriving on the card (card statements) ----------------
$billCredit = fn($m, $d, $card = true) => NonSpendRules::reason($m, $d, 'credit', $card) === 'card_bill_payment';
check('BBPS bill payment received', $billCredit('BBPS Payment', 'Credit card bill payment received via BBPS'));
check('BBPS credit card bill payment', $billCredit('BBPS payment', 'BBPS credit card bill payment received'));
check('payment received on card', $billCredit('Bank Credit Card Payment', 'Payment received on bank credit card'));
check('card refund is not a bill payment', !$billCredit('Bank Credit Card', 'Refund/credit to bank credit card'));
check('cashback is not a bill payment', !$billCredit('Online Shop', 'Cashback credited on credit card payment'));
check('merchant refund is not a bill payment', !$billCredit('Online Shop', 'Refund for returned order'));
check('salary credit is untouched', NonSpendRules::reason('Employer', 'Salary/NEFT credit', 'credit', false) === null);
check('bill-payment credit rule off outside card statements', !$billCredit('BBPS Payment', 'Credit card bill payment received via BBPS', false));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
