<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Tests for switching the subscription plan in the Stripe customer portal (WSB Merito).
 *
 * @package    paygw_stripe
 * @category   test
 * @copyright  2026 WSB Merito
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace paygw_stripe\local\service;

defined('MOODLE_INTERNAL') || die();

use paygw_stripe\local\model\subscription as subscription_model;
use paygw_stripe\tests\fixtures\stripe_testcase;
use Stripe\Product;
use Stripe\Subscription;
use Stripe\Service\CustomerService;
use Stripe\Service\ProductService;
use Stripe\Service\SubscriptionService;
use Stripe\Service\BillingPortal\BillingPortalServiceFactory;
use Stripe\Service\BillingPortal\SessionService as PortalSessionService;

require_once(__DIR__ . '/../../fixtures/stripe_testcase.php');

/**
 * Plan switching: sync of the enrolment, reconciliation, portal flow and the actions on "My subscriptions".
 *
 * @covers \paygw_stripe\local\service\subscription_service
 */
final class plan_switch_test extends stripe_testcase {
    /**
     * A subscription plan: a course with a fee enrolment instance on a payment account of the given type.
     *
     * @param string $productid Stripe product mapped to the instance ('' = no mapping)
     * @param string $type Payment type of the account
     * @return \stdClass enrol instance
     */
    private function plan(string $productid, string $type = 'subscription'): \stdClass {
        global $DB;
        set_config('enrol_plugins_enabled', 'manual,fee');
        $account = $this->getDataGenerator()->get_plugin_generator('core_payment')->create_payment_account(
            ['gateways' => 'stripe']
        );
        $gateway = $DB->get_record(
            'payment_gateways',
            ['accountid' => $account->get('id'), 'gateway' => 'stripe'],
            '*',
            MUST_EXIST
        );
        $DB->set_field('payment_gateways', 'config', json_encode(['type' => $type, 'apikey' => 'pk_test',
            'secretkey' => 'sk_test']), ['id' => $gateway->id]);
        $course = $this->getDataGenerator()->create_course();
        $plugin = enrol_get_plugin('fee');
        $instance = $DB->get_record('enrol', ['id' => $plugin->add_instance($course, ['cost' => 10, 'currency' => 'PLN',
            'customint1' => $account->get('id')])]);
        if ($productid !== '') {
            $DB->insert_record('paygw_stripe_products', (object) ['component' => 'enrol_fee', 'paymentarea' => 'fee',
                'itemid' => $instance->id, 'productid' => $productid]);
        }
        return $instance;
    }

    /**
     * A user enrolled through $instance with a subscription record for $productid.
     *
     * @param \stdClass $instance
     * @param string $productid
     * @return array [user, subscription model]
     */
    private function subscriber(\stdClass $instance, string $productid): array {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        enrol_get_plugin('fee')->enrol_user($instance, $user->id);
        $id = $DB->insert_record('paygw_stripe_subscriptions', (object) ['userid' => $user->id,
            'subscriptionid' => 'sub_switch', 'customerid' => 'cus_switch', 'status' => 'active',
            'productid' => $productid, 'priceid' => 'price_' . $productid, 'component' => 'enrol_fee',
            'paymentarea' => 'fee', 'itemid' => $instance->id, 'delivered' => 1]);
        return [$user, subscription_model::from_record($DB->get_record('paygw_stripe_subscriptions', ['id' => $id]))];
    }

    /**
     * A Stripe subscription on the given product.
     *
     * @param string $productid
     * @param string $status
     * @param string|null $priceid Default: price_<product>
     * @return Subscription
     */
    private function stripe_sub(string $productid, string $status = 'active', ?string $priceid = null): Subscription {
        return Subscription::constructFrom(['id' => 'sub_switch', 'object' => 'subscription', 'status' => $status,
            'customer' => 'cus_switch', 'items' => ['object' => 'list', 'data' => [['id' => 'si_switch',
            'object' => 'subscription_item', 'current_period_end' => time() + YEARSECS,
            'price' => ['id' => $priceid ?? 'price_' . $productid, 'object' => 'price', 'product' => $productid]]]]]);
    }

    /**
     * Whether the user has an enrolment through the instance.
     *
     * @param \stdClass $instance
     * @param \stdClass $user
     * @return bool
     */
    private function enrolled(\stdClass $instance, \stdClass $user): bool {
        global $DB;
        return $DB->record_exists('user_enrolments', ['enrolid' => $instance->id, 'userid' => $user->id]);
    }

    /**
     * A plan change in the portal moves the enrolment to the new plan and updates the record; repeating is a no-op.
     */
    public function test_sync_moves_enrolment_to_new_plan(): void {
        global $DB;
        $monthly = $this->plan('prod_monthly');
        $yearly = $this->plan('prod_yearly');
        [$user, $moodlesub] = $this->subscriber($monthly, 'prod_monthly');
        $subscriptions = $this->mock_stripe_service('subscriptions', SubscriptionService::class);
        $subscriptions->method('retrieve')->willReturn($this->stripe_sub('prod_yearly'));
        $service = new subscription_service($this->client);

        $this->assertTrue($service->sync_subscription($moodlesub));

        $this->assertTrue($this->enrolled($yearly, $user));
        $this->assertFalse($this->enrolled($monthly, $user));
        $record = $DB->get_record('paygw_stripe_subscriptions', ['id' => $moodlesub->id]);
        $this->assertSame('prod_yearly', $record->productid);
        $this->assertSame('price_prod_yearly', $record->priceid);
        $this->assertSame((string) $yearly->id, (string) $record->itemid);
        $this->assertSame('enrol_fee', $record->component);
        // No payment record: the change is paid in Stripe.
        $this->assertSame(0, $DB->count_records('payments'));

        // The webhook arriving at the second endpoint, or the return from the portal, changes nothing more.
        $this->assertFalse($service->sync_subscription(subscription_model::from_record($record)));
        $this->assertTrue($this->enrolled($yearly, $user));
    }

    /**
     * Same product: only the status is stored; a new price of the same product is remembered.
     */
    public function test_sync_same_product_keeps_plan(): void {
        global $DB;
        $monthly = $this->plan('prod_monthly');
        [$user, $moodlesub] = $this->subscriber($monthly, 'prod_monthly');
        $sub = $this->stripe_sub('prod_monthly', 'past_due', 'price_new');
        $subscriptions = $this->mock_stripe_service('subscriptions', SubscriptionService::class);
        $subscriptions->method('retrieve')->willReturn($sub);

        $this->assertFalse((new subscription_service($this->client))->sync_subscription($moodlesub));

        $record = $DB->get_record('paygw_stripe_subscriptions', ['id' => $moodlesub->id]);
        $this->assertSame('past_due', $record->status);
        $this->assertSame('price_new', $record->priceid);
        $this->assertTrue($this->enrolled($monthly, $user));
    }

    /**
     * A product that is not a subscription plan in Moodle changes nothing (the user keeps access).
     */
    public function test_sync_unknown_product_keeps_plan(): void {
        global $DB;
        $monthly = $this->plan('prod_monthly');
        [$user, $moodlesub] = $this->subscriber($monthly, 'prod_monthly');
        $subscriptions = $this->mock_stripe_service('subscriptions', SubscriptionService::class);
        $subscriptions->method('retrieve')->willReturn($this->stripe_sub('prod_other'));
        $products = $this->mock_stripe_service('products', ProductService::class);
        $products->method('retrieve')->willReturn(Product::constructFrom(['id' => 'prod_other', 'metadata' => []]));

        $this->assertFalse((new subscription_service($this->client))->sync_subscription($moodlesub));

        $this->assertTrue($this->enrolled($monthly, $user));
        $this->assertSame('prod_monthly', $DB->get_field('paygw_stripe_subscriptions', 'productid', ['id' => $moodlesub->id]));
    }

    /**
     * A product of a one-time payment account is never treated as a plan.
     */
    public function test_sync_ignores_non_subscription_account(): void {
        $monthly = $this->plan('prod_monthly');
        $course = $this->plan('prod_course', 'onetime');
        [$user, $moodlesub] = $this->subscriber($monthly, 'prod_monthly');
        $subscriptions = $this->mock_stripe_service('subscriptions', SubscriptionService::class);
        $subscriptions->method('retrieve')->willReturn($this->stripe_sub('prod_course'));

        $this->assertFalse((new subscription_service($this->client))->sync_subscription($moodlesub));

        $this->assertTrue($this->enrolled($monthly, $user));
        $this->assertFalse($this->enrolled($course, $user));
    }

    /**
     * Without a product mapping in Moodle the plan is found through the moodle_* metadata of the Stripe product.
     */
    public function test_sync_finds_plan_by_product_metadata(): void {
        $monthly = $this->plan('prod_monthly');
        $yearly = $this->plan('');
        [$user, $moodlesub] = $this->subscriber($monthly, 'prod_monthly');
        $subscriptions = $this->mock_stripe_service('subscriptions', SubscriptionService::class);
        $subscriptions->method('retrieve')->willReturn($this->stripe_sub('prod_meta'));
        $products = $this->mock_stripe_service('products', ProductService::class);
        $products->method('retrieve')->with('prod_meta')->willReturn(Product::constructFrom(['id' => 'prod_meta',
            'metadata' => ['moodle_component' => 'enrol_fee', 'moodle_paymentarea' => 'fee',
            'moodle_enrol_id' => (string) $yearly->id]]));

        $this->assertTrue((new subscription_service($this->client))->sync_subscription($moodlesub));

        $this->assertTrue($this->enrolled($yearly, $user));
        $this->assertFalse($this->enrolled($monthly, $user));
    }

    /**
     * The daily reconciliation catches up on a plan change whose webhook was lost.
     */
    public function test_reconcile_catches_up_on_plan_change(): void {
        $monthly = $this->plan('prod_monthly');
        $yearly = $this->plan('prod_yearly');
        [$user, $moodlesub] = $this->subscriber($monthly, 'prod_monthly');
        $subscriptions = $this->mock_stripe_service('subscriptions', SubscriptionService::class);
        $subscriptions->method('retrieve')->willReturn($this->stripe_sub('prod_yearly'));

        $this->assertSame(
            ['planchanged', 'active'],
            (new subscription_service($this->client))->reconcile_subscription($moodlesub)
        );
        $this->assertTrue($this->enrolled($yearly, $user));
        $this->assertFalse($this->enrolled($monthly, $user));
    }

    /**
     * "Change plan" opens the portal on choosing a plan for this subscription and returns with action=planreturn.
     */
    public function test_load_portal_subscription_update_flow(): void {
        $subscriptions = $this->mock_stripe_service('subscriptions', SubscriptionService::class);
        $subscriptions->method('retrieve')->willReturn($this->stripe_sub('prod_monthly'));
        $customers = $this->mock_stripe_service('customers', CustomerService::class);
        $customers->method('retrieve')->willReturn(\Stripe\Customer::constructFrom(['id' => 'cus_switch']));
        $portal = $this->mock_stripe_service('billingPortal', BillingPortalServiceFactory::class);
        $sessions = $this->createMock(PortalSessionService::class);
        $portal->method('__get')->with('sessions')->willReturn($sessions);
        $payload = [];
        $sessions->expects($this->once())->method('create')
            ->willReturnCallback(function (array $params) use (&$payload): \Stripe\BillingPortal\Session {
                $payload = $params;
                return \Stripe\BillingPortal\Session::constructFrom(['id' => 'bps_1', 'url' => 'https://example.test/portal']);
            });

        $moodlesub = new subscription_model(7, 42, 'sub_switch', 'cus_switch', 'active', 'prod_monthly', 'price_monthly');
        (new subscription_service($this->client))->load_portal($moodlesub, 'subscription_update');

        $this->assertSame('subscription_update', $payload['flow_data']['type']);
        $this->assertSame('sub_switch', $payload['flow_data']['subscription_update']['subscription']);
        $this->assertStringContainsString('action=planreturn', $payload['return_url']);
        $this->assertStringContainsString('subscriptionid=7', $payload['return_url']);
        $this->assertStringContainsString('from=prod_monthly', $payload['return_url']);
        $this->assertStringNotContainsString('&amp;', $payload['return_url']);
        $this->assertSame($payload['return_url'], $payload['flow_data']['after_completion']['redirect']['return_url']);
    }

    /**
     * Provider of subscription states and the actions shown for them (first = main button).
     *
     * @return array
     */
    public static function actions_provider(): array {
        return [
            'active' => ['active', false, ['changeplan', 'portal', 'cancel']],
            'trialing' => ['trialing', false, ['changeplan', 'portal', 'cancel']],
            'past due' => ['past_due', false, ['portal', 'cancel']],
            'unpaid' => ['unpaid', false, ['portal', 'cancel']],
            'cancelled at period end' => ['active', true, ['resume']],
            'ended' => ['canceled', false, []],
        ];
    }

    /**
     * Actions on "My subscriptions" depend on the state of the subscription.
     *
     * @dataProvider actions_provider
     * @param string $status
     * @param bool $ending
     * @param array $expected
     */
    public function test_subscription_actions(string $status, bool $ending, array $expected): void {
        $moodlesub = new subscription_model(7, 42, 'sub_switch', 'cus_switch', $status, 'prod_monthly', 'price_monthly');
        $actions = subscription_service::get_subscription_actions($moodlesub, $status, $ending);
        $this->assertSame($expected, array_column($actions, 'action'));
    }
}
