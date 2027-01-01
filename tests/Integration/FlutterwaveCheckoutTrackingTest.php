<?php

namespace Tests\Integration;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\OrderTransaction;
use FlutterwaveFluentCart\FlutterwaveGateway;
use FlutterwaveFluentCart\FlutterwaveHelper;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;

class FlutterwaveCheckoutTrackingTest extends WPTestCase
{
    protected function tearDown(): void
    {
        remove_all_filters('pre_http_request');
        parent::tearDown();
    }

    public function test_the_first_checkout_does_not_start_the_tracking(): void
    {
        delete_option(FlutterwaveHelper::CHECKOUTS_SINCE_OPTION);

        FlutterwaveHelper::saveCheckout($this->createTransaction(time()), $this->checkoutArgs());

        $this->assertFalse(get_option(FlutterwaveHelper::CHECKOUTS_SINCE_OPTION));
    }

    public function test_boot_starts_the_tracking_once(): void
    {
        delete_option(FlutterwaveHelper::CHECKOUTS_SINCE_OPTION);
        (new FlutterwaveGateway())->boot();
        $this->assertGreaterThan(0, (int) get_option(FlutterwaveHelper::CHECKOUTS_SINCE_OPTION));

        update_option(FlutterwaveHelper::CHECKOUTS_SINCE_OPTION, 12345);
        (new FlutterwaveGateway())->boot();
        $this->assertSame(12345, (int) get_option(FlutterwaveHelper::CHECKOUTS_SINCE_OPTION));
    }

    /**
     * @dataProvider trackingStarts
     */
    public function test_only_an_order_placed_after_the_tracking_started_can_be_cancelled(int $daysAgo, bool $expected): void
    {
        update_option(FlutterwaveHelper::CHECKOUTS_SINCE_OPTION, time() - $daysAgo * DAY_IN_SECONDS);

        $gateway = new FlutterwaveGateway();
        $gateway->settings->settings['test_public_key'] = 'FLWPUBK_TEST-1';
        $gateway->settings->settings['test_secret_key'] = Helper::encryptKey('FLWSECK_TEST-1');
        $transaction = $this->createTransaction(time() - 3 * DAY_IN_SECONDS);
        $transaction->meta = [FlutterwaveHelper::CHECKOUTS_META_KEY => [[
            'tx_ref'     => 'ref_1',
            'public_key' => 'FLWPUBK_TEST-1',
            'closes_at'  => time() - DAY_IN_SECONDS,
        ]]];
        $transaction->save();

        add_filter('pre_http_request', function ($pre, $args, $url) {
            $attempt = ['tx_ref' => 'ref_1', 'status' => 'failed', 'payment_type' => 'card'];
            $body = strpos($url, 'verify_by_reference') !== false
                ? ['status' => 'success', 'data' => $attempt]
                : ['status' => 'success', 'data' => [$attempt], 'meta' => ['page_info' => ['total' => 1]]];

            return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode($body), 'headers' => [], 'cookies' => []];
        }, 10, 3);

        $this->assertSame($expected, $gateway->confirmAutoCancel(false, [
            'order'        => $transaction->order,
            'transactions' => [$transaction->fresh()],
        ]));
    }

    public function trackingStarts(): array
    {
        return [
            'before the order' => [4, true],
            'after the order'  => [1, false],
        ];
    }

    private function checkoutArgs(): array
    {
        return ['tx_ref' => 'ref_1', 'public_key' => 'pk', 'configurations' => ['session_duration' => 1440]];
    }

    private function createTransaction(int $createdAt): OrderTransaction
    {
        $order = (new OrderFactory())->create([
            'customer_id'    => (new CustomerFactory())->create()->id,
            'currency'       => 'NGN',
            'payment_method' => 'flutterwave',
            'mode'           => 'test',
            'payment_status' => Status::PAYMENT_PENDING,
        ]);

        $transaction = OrderTransaction::query()->create([
            'order_id'         => $order->id,
            'transaction_type' => Status::TRANSACTION_TYPE_CHARGE,
            'payment_method'   => 'flutterwave',
            'payment_mode'     => 'test',
            'status'           => Status::TRANSACTION_PENDING,
            'currency'         => 'NGN',
            'total'            => 10000,
            'uuid'             => md5(wp_generate_uuid4()),
        ]);
        OrderTransaction::query()->where('id', $transaction->id)->update(['created_at' => gmdate('Y-m-d H:i:s', $createdAt)]);

        return $transaction->fresh();
    }
}
