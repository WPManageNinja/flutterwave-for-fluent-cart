<?php

namespace FlutterwaveFluentCart;

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use FluentCart\App\App;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Services\DateTime\DateTime;
use FluentCart\Framework\Support\Arr;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\Api\CurrencySettings;

class FlutterwaveHelper
{
    /**
     * How long a checkout popup can take a payment. 1440 is Flutterwave's maximum.
     */
    const SESSION_DURATION_MINUTES = 1440;

    const CHECKOUTS_META_KEY = 'flutterwave_checkouts';

    const CHECKOUTS_SINCE_OPTION = 'flutterwave_fct_checkouts_since';

    public static function getFlutterwaveKeys()
    {
        $settings = (new Settings\FlutterwaveSettingsBase());

        $mode = $settings->getMode();

        if ($mode === 'live') {
            $publicKey = $settings->get('live_public_key');
            $secretKey = $settings->get('live_secret_key');
        } else {
            $publicKey = $settings->get('test_public_key');
            $secretKey = $settings->get('test_secret_key');
        }

        return [
            'public_key' => trim($publicKey),
            'secret_key' => trim($secretKey),
        ];
    }

    public static function mapIntervalToFlutterwave($interval)
    {
        $intervalMaps = [
            'daily'       => 'daily',
            'weekly'      => 'weekly',
            'monthly'     => 'monthly',
            'quarterly'   => 'quarterly',
            'half_yearly' => 'bi-annually',
            'yearly'      => 'yearly',
        ];

        return $intervalMaps[$interval] ?? 'monthly';
    }

    public static function getFctSubscriptionStatus($status)
    {
        $statusMap = [
            'active'    => Status::SUBSCRIPTION_ACTIVE,
            'cancelled' => Status::SUBSCRIPTION_CANCELED,
            'expired'   => Status::SUBSCRIPTION_EXPIRED,
        ];

        return $statusMap[$status] ?? Status::SUBSCRIPTION_ACTIVE;
    }

    public static function getOrderFromTransactionHash($transactionHash)
    {
        $orderTransaction = OrderTransaction::query()
            ->where('uuid', $transactionHash)
            ->where('payment_method', 'flutterwave')
            ->first();

        if ($orderTransaction) {
            return Order::query()->where('id', $orderTransaction->order_id)->first();
        }

        return null;
    }

    public static function getOrderFromTxRef($txRef)
    {
        $parts = explode('_', $txRef);
        $transactionHash = $parts[0] ?? '';

        return self::getOrderFromTransactionHash($transactionHash);
    }

    /**
     * The verified charge must be in the transaction's currency and cover its total;
     * the inline checkout amount comes from the browser and can be altered.
     *
     * @param array $charge Verified Flutterwave transaction data
     * @param OrderTransaction $transaction
     * @return true|\WP_Error
     */
    public static function validateChargeCoversTransaction(array $charge, OrderTransaction $transaction)
    {
        $paidCurrency = strtoupper((string) Arr::get($charge, 'currency'));
        $paidAmount = self::convertToLowestUnit(Arr::get($charge, 'amount', 0), $paidCurrency);
        $expectedCurrency = strtoupper($transaction->currency);

        if ($paidCurrency === $expectedCurrency && $paidAmount >= (int) $transaction->total) {
            return true;
        }

        fluent_cart_add_log(
            __('Flutterwave Payment Mismatch', 'flutterwave-for-fluent-cart'),
            sprintf(
                /* translators: 1: Flutterwave transaction ID, 2: paid amount, 3: paid currency, 4: expected amount, 5: expected currency */
                __('Flutterwave transaction %1$s paid %2$s %3$s, expected %4$s %5$s. The payment was not confirmed.', 'flutterwave-for-fluent-cart'),
                Arr::get($charge, 'id'),
                $paidAmount / 100,
                $paidCurrency,
                $transaction->total / 100,
                $expectedCurrency
            ),
            'error',
            [
                'module_name' => 'order',
                'module_id'   => $transaction->order_id,
            ]
        );

        return new \WP_Error(
            'flutterwave_payment_mismatch',
            __('The payment does not match the order total.', 'flutterwave-for-fluent-cart')
        );
    }

    public static function checkCurrencySupport()
    {
        $currency = CurrencySettings::get('currency');

        if (!in_array(strtoupper($currency), self::getFlutterwaveSupportedCurrencies())) {
            wp_send_json([
                'status'  => 'failed',
                'message' => __('Flutterwave does not support the currency you are using!', 'flutterwave-for-fluent-cart')
            ], 422);
        }
    }

    public static function getFlutterwaveSupportedCurrencies(): array
    {
        return apply_filters('flutterwave-for-fluent-cart/supported_currencies', [
            'NGN', 'USD', 'EUR', 'GBP', 'CAD', 'GHS', 'KES', 'ZAR', 'TZS', 'UGX',
            'RWF', 'XAF', 'XOF', 'ZMW', 'MWK', 'SLL', 'MZN', 'AED', 'EGP',
            'MAD', 'INR', 'ETB', 'ILS', 'JPY', 'KRW', 'MYR', 'PHP', 'SGD', 'THB',
            'TRY', 'VND', 'XCD', 'XPF', 'YER', 'ZMW', 'ZAR', 'INR', 'BRL', 'ARS'
        ]);
    }

    public static function getSubscriptionUpdateData($flutterwaveSubscription, $subscriptionModel)
    {
        $status = self::getFctSubscriptionStatus(Arr::get($flutterwaveSubscription, 'data.status'));

        $subscriptionUpdateData = array_filter([
            'current_payment_method' => 'flutterwave',
            'status'                 => $status
        ]);

        if ($status === Status::SUBSCRIPTION_CANCELED) {
            $subscriptionUpdateData['canceled_at'] = DateTime::gmtNow()->format('Y-m-d H:i:s');
        }

        $nextDue = Arr::get($flutterwaveSubscription, 'data.next_due');
        if ($nextDue) {
            $subscriptionUpdateData['next_billing_date'] = DateTime::anyTimeToGmt($nextDue)->format('Y-m-d H:i:s');
        }

        return $subscriptionUpdateData;
    }

    public static function calculateNextBillingDate($subscriptionModel)
    {
        $interval = $subscriptionModel->billing_interval;
        $trialDays = $subscriptionModel->trial_days;

        $currentNextBillingDate = $subscriptionModel->next_billing_date;

        if ($currentNextBillingDate) {
            $now = DateTime::anyTimeToGmt($currentNextBillingDate);
        } else {
            $now = DateTime::gmtNow();
            if ($trialDays > 0) {
                $now->addDays($trialDays);
            }
        }
       
        switch ($interval) {
            case 'daily':
                $now->addDay();
                break;
            case 'weekly':
                $now->addWeek();
                break;
            case 'monthly':
                $now->addMonth();
                break;
            case 'quarterly':
                $now->addMonths(3);
                break;
            case 'half_yearly':
                $now->addMonths(6);
                break;
            case 'yearly':
                $now->addYear();
                break;
            default:
                $now->addMonth();
        }

        return $now->format('Y-m-d H:i:s');
    }

    public static function getFirstTransactionByVendorChargeId($subscriptionId)
    {
        $transaction = OrderTransaction::query()
            ->where('subscription_id', $subscriptionId)
            ->where('payment_method', 'flutterwave')
            ->where('vendor_charge_id', '!=', '')
            ->where('status', Status::TRANSACTION_SUCCEEDED)
            ->orderBy('id', 'asc')
            ->first();

        return $transaction ? ($transaction->vendor_charge_id ?? '') : '';
    }

    /**
     * Keep every popup opened for a transaction, with the values really sent.
     * A popup without a valid time limit gets closes_at 0: it can stay open forever.
     */
    public static function saveCheckout(OrderTransaction $transaction, $checkoutArgs)
    {
        // Transactions older than this can have popups that were never saved.
        add_option(self::CHECKOUTS_SINCE_OPTION, time(), '', false);

        $minutes = Arr::get($checkoutArgs, 'configurations.session_duration');
        $hasLimit = is_numeric($minutes) && $minutes >= 1 && $minutes <= 1440;

        $checkout = [
            'tx_ref'     => (string) Arr::get($checkoutArgs, 'tx_ref'),
            'public_key' => (string) Arr::get($checkoutArgs, 'public_key'),
            // The extra hour covers a popup that loads after this request.
            'closes_at'  => $hasLimit ? time() + (int) ceil($minutes * MINUTE_IN_SECONDS) + HOUR_IN_SECONDS : 0,
        ];

        $db = App::db();
        $db->beginTransaction();

        try {
            // A webhook can write this meta while checkout waits for Flutterwave.
            $current = OrderTransaction::query()->where('id', $transaction->id)->lockForUpdate()->first();
            $meta = (array) $current->meta;
            $meta[self::CHECKOUTS_META_KEY] = array_merge(Arr::get($meta, self::CHECKOUTS_META_KEY, []), [$checkout]);
            $current->meta = $meta;
            $current->save();
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        $transaction->meta = $meta;
        $transaction->syncOriginalAttribute('meta');
    }

    public static function formatAmountForFlutterwave($amount, $currency)
    {
       
        return round($amount / 100, 2);
    }

    public static function convertToLowestUnit($amount, $currency)
    { 
        return (int) round($amount * 100);
    }
}
