<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\District;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Region;
use App\Models\User;
use App\Models\Ward;
use App\Notifications\CustomerPasswordCode;
use Database\Seeders\TanzaniaLocationsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Snippe\Snippe;
use Snippe\SnippeException;
use Tests\TestCase;

class FishHappyMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_mobile_account_shipping_order_and_payment_flow(): void
    {
        $keys = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($keys, $privateKey);
        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => openssl_pkey_get_details($keys)['key'],
            'services.snippe.url' => 'https://api.snippe.sh',
            'services.snippe.key' => 'test-key',
            'services.snippe.webhook_secret' => 'test-secret',
        ]);
        app(ClientRepository::class)->createPersonalAccessGrantClient('Fish Happy', 'customers');

        $registration = ['name' => 'Fish Customer', 'email' => 'customer@example.com', 'phone' => '0712345678', 'password' => 'Password123'];
        $this->postJson('/api/cstmr/register', $registration)->assertCreated();
        $token = $this->postJson('/api/cstmr/login', $registration)->assertOk()->json('token');
        $this->withToken($token);

        $category = ProductCategory::create(['name' => 'Fish']);
        $fish = Product::create(['category_id' => $category->id, 'name' => 'Kingfish', 'price' => 3000]);
        $this->getJson('/api/cstmr/products')->assertOk()->assertJsonPath('0.name', 'Kingfish');
        $this->postJson("/api/cstmr/products/{$fish->id}/favourites")->assertOk();
        $this->getJson('/api/cstmr')->assertOk()->assertJsonPath('favorites.0.id', $fish->id)->assertJsonMissingPath('password');
        $this->postJson('/api/cstmr', [...$registration, 'name' => 'New Name'])->assertOk()->assertJsonPath('name', 'New Name');

        $region = Region::create(['name' => 'Region', 'napa_region_id' => 'r1']);
        $district = District::create(['name' => 'District', 'napa_district_id' => 'd1', 'region_id' => $region->id]);
        Ward::create(['name' => 'Ward', 'napa_ward_id' => 'w1', 'region_id' => $region->id, 'district_id' => $district->id]);
        $addressId = $this->postJson('/api/v1/create_shipping', [
            'napa_ward_id' => 'w1',
            'napa_street_id' => 's1',
            'street_name' => 'Street',
            'napa_street_road_id' => 'rd1',
            'street_road_name' => 'Road',
            'contact_name' => 'Fish Customer',
            'phone_number' => '0712345678',
        ])->assertOk()->json('address.id');

        $orderId = $this->postJson("/api/cstmr/orders?shipping_id=$addressId", [
            'products' => [['id' => $fish->id, 'quantity' => 2]],
        ])->assertOk()->assertJsonPath('shipping_id', $addressId)->json('id');

        Http::preventStrayRequests();
        $checkoutUrl = 'https://snippe.me/checkout/test';
        $session = ['reference' => 'sess_test', 'currency' => 'TZS', 'amount' => 6000];
        Http::fake([
            'https://api.snippe.sh/api/v1/sessions' => Http::sequence()
                ->push(['data' => [...$session, 'checkout_url' => $checkoutUrl]], 201)
                ->push(['data' => ['reference' => 'sess_retry', 'checkout_url' => 'https://snippe.me/checkout/retry']], 201),
            'https://api.snippe.sh/api/v1/sessions/sess_test' => Http::sequence()
                ->push(['data' => [...$session, 'status' => 'active']])
                ->push(['data' => [...$session, 'status' => 'pending']])
                ->push(['data' => [...$session, 'status' => 'cancelled']]),
        ]);

        $this->getJson("/api/cstmr/orders/$orderId/payments")->assertOk()->assertJsonPath('url', $checkoutUrl);
        $payment = Payment::where('order_id', $orderId)->firstOrFail();
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'PENDING', 'payment_method' => 'SNIPPE']);
        $this->get(route('payments.snippe.callback', ['reference' => $payment->transaction_id]))
            ->assertOk()->assertViewHas('status', 'PENDING');
        Http::assertSent(fn ($request) => $request->method() === 'POST' &&
            $request->url() === 'https://api.snippe.sh/api/v1/sessions' &&
            $request->hasHeader('Authorization', 'Bearer test-key') &&
            $request->hasHeader('Idempotency-Key', $payment->transaction_id) &&
            $request['amount'] === 6000 &&
            $request['currency'] === 'TZS' &&
            $request['metadata']['order_id'] === (string) $orderId);

        $this->getJson("/api/cstmr/orders/$orderId/payments")->assertOk()->assertJsonPath('url', $checkoutUrl);
        $this->getJson("/api/cstmr/orders/$orderId")->assertOk()->assertJsonPath('paid', false);
        $this->getJson("/api/cstmr/orders/$orderId/payments")->assertOk()->assertJsonPath('url', 'https://snippe.me/checkout/retry');
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'CANCELLED']);

        $event = [
            'type' => 'payment.completed',
            'data' => [
                'session_reference' => 'sess_retry',
                'status' => 'completed',
                'amount' => ['value' => 6000, 'currency' => 'TZS'],
            ],
        ];
        $webhook = '/api/payments/snippe/webhook';
        $this->postJson($webhook, $event)->assertUnauthorized();

        $sendWebhook = function (array $payload) use ($webhook) {
            $timestamp = (string) now()->timestamp;
            $body = json_encode($payload, JSON_THROW_ON_ERROR);

            return $this->call('POST', $webhook, server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
                'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, 'test-secret'),
            ], content: $body);
        };
        $wrongAmount = $event;
        $wrongAmount['data']['amount']['value'] = 5000;
        $sendWebhook($wrongAmount)->assertUnprocessable();
        $failed = $event;
        $failed['type'] = 'payment.failed';
        $failed['data']['status'] = 'failed';
        $sendWebhook($failed)->assertOk();
        $this->assertDatabaseHas('payments', ['tracking_id' => 'sess_retry', 'status' => 'PENDING']);
        $sendWebhook($event)->assertOk()->assertJsonPath('received', true);
        $sendWebhook($event)->assertOk();
        $this->assertDatabaseHas('payments', ['tracking_id' => 'sess_retry', 'status' => 'COMPLETED']);
        $this->getJson("/api/cstmr/orders/$orderId")->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('paid', true);
        $this->getJson("/api/cstmr/orders/$orderId/payments")->assertConflict();

        $newPassword = ['old_password' => 'Password123', 'new_password' => 'NewPassword123', 'new_password_confirmation' => 'NewPassword123'];
        $this->postJson('/api/cstmr/change_password', $newPassword)->assertOk();

        $other = [...$registration, 'email' => 'other@example.com'];
        $otherToken = $this->postJson('/api/cstmr/register', $other)->assertCreated()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->getJson("/api/cstmr/orders/$orderId")->assertNotFound();
        $this->getJson("/api/cstmr/orders/$orderId/payments")->assertNotFound();
    }

    public function test_mobile_money_push_reuses_pending_payment_and_confirms_order(): void
    {
        config(['services.snippe.url' => 'https://api.snippe.sh', 'services.snippe.key' => 'test-key', 'services.snippe.webhook_secret' => null]);
        $customer = Customer::create(['name' => 'Fish Customer', 'email' => 'fish@example.com', 'phone' => '0712345678', 'password' => 'Password123']);
        Passport::actingAs($customer);
        $order = $customer->orders()->create(['status' => 'pending']);
        $category = ProductCategory::create(['name' => 'Fish']);
        $fish = Product::create(['category_id' => $category->id, 'name' => 'Kingfish', 'price' => 3000]);
        $order->products()->attach($fish, ['quantity' => 2]);

        $path = "/api/cstmr/orders/{$order->id}/payments/mobile-money";
        $transfer = ['reference' => 'pi_test', 'amount' => ['currency' => 'TZS', 'value' => 6000], 'status' => 'pending'];
        $snippe = $this->partialMock(Snippe::class);
        $snippe->shouldReceive('request')->withArgs(function (string $method, string $endpoint, array $body, array $headers) use ($order) {
            $attempt = Payment::where('order_id', $order->id)->where('status', 'NEW')->firstOrFail();

            return $method === 'POST' && $endpoint === '/payments' &&
                $headers === ['Idempotency-Key: '.substr(hash('sha256', $attempt->transaction_id), 0, 30)] &&
                $body['payment_type'] === 'mobile' &&
                $body['phone_number'] === '255712345678' &&
                $body['details'] === ['amount' => 6000, 'currency' => 'TZS'] &&
                $body['customer'] === ['firstname' => 'Fish', 'lastname' => 'Customer', 'email' => 'fish@example.com'] &&
                $body['webhook_url'] === route('payments.snippe.webhook') &&
                $body['metadata'] === ['order_id' => (string) $order->id, 'payment_id' => $attempt->transaction_id];
        })->once()->andThrow(new SnippeException('Network error'));
        $snippe->shouldReceive('request')->withArgs(fn ($method, $endpoint, $body, $headers) => $method === 'POST' && $endpoint === '/payments' &&
            $headers === ['Idempotency-Key: '.substr(hash('sha256', Payment::where('order_id', $order->id)->sole()->transaction_id), 0, 30)]
        )->once()->andReturn(['data' => $transfer]);
        $snippe->shouldReceive('request')->with('GET', '/payments/pi_test')->twice()
            ->andReturn(['data' => $transfer], ['data' => [...$transfer, 'status' => 'completed']]);

        $this->getJson($path)->assertOk()->assertJsonPath('status', 'unpaid');
        $this->postJson($path, ['phone_number' => ['invalid']])->assertUnprocessable();
        $this->postJson($path, ['phone_number' => '0712 345 678'])->assertStatus(502);
        $this->postJson($path, ['phone_number' => '0712 345 678'])->assertCreated()
            ->assertJsonPath('status', 'pending')->assertJsonPath('amount', 6000);

        $payment = Payment::where('tracking_id', 'pi_test')->firstOrFail();
        $this->postJson($path, ['phone_number' => '0712345678'])->assertOk()->assertJsonPath('reference', $payment->transaction_id);
        $this->postJson(route('payments.snippe.webhook'), [
            'type' => 'payment.completed',
            'data' => [...$transfer, 'status' => 'completed'],
        ])->assertNoContent();
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'PENDING']);

        $this->artisan('snippe:reconcile')->assertSuccessful();
        $this->getJson($path)->assertOk()->assertJsonPath('status', 'completed');
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'COMPLETED']);
        $this->postJson($path, ['phone_number' => '0712345678'])->assertConflict();
    }

    public function test_order_payment_history_is_available_only_to_the_customer(): void
    {
        $customer = Customer::create(['name' => 'Fish Customer', 'email' => 'fish@example.com', 'phone' => '0712345678', 'password' => 'Password123']);
        $order = $customer->orders()->create(['status' => 'pending']);
        Payment::create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'transaction_id' => 'local-reference',
            'tracking_id' => 'provider-reference',
            'payment_method' => 'SNIPPE_MOBILE',
            'amount' => 6000,
            'status' => 'COMPLETED',
        ]);
        $path = "/api/cstmr/orders/{$order->id}/payments/history";

        $this->getJson($path)->assertUnauthorized();
        $other = Customer::create(['name' => 'Other Customer', 'email' => 'other@example.com', 'phone' => '0782345678', 'password' => 'Password123']);
        Passport::actingAs($other);
        $this->getJson($path)->assertNotFound();

        Passport::actingAs($customer);
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.0.reference', 'local-reference')
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.amount', '6000.00')
            ->assertJsonMissingPath('data.0.tracking_id');
    }

    public function test_customer_password_reset_and_admin_views(): void
    {
        Notification::fake();
        $customer = Customer::create(['name' => 'Customer', 'email' => 'customer@example.com', 'phone' => '0712345678', 'password' => 'Original123']);
        $this->postJson('/api/cstmr/password/email', ['email' => $customer->email])->assertOk();
        Notification::assertSentOnDemand(CustomerPasswordCode::class);
        $token = app('auth.password')->broker('customers')->createToken($customer);
        $this->postJson('/api/cstmr/password/reset', [
            'email' => $customer->email, 'token' => $token,
            'password' => 'Updated123', 'password_confirmation' => 'Updated123',
        ])->assertOk();

        $this->get('/login')->assertOk()->assertSee('password');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect('/home');
        $this->get('/home')->assertOk()->assertViewIs('home');
        $this->get('/products')->assertOk()->assertViewIs('products.index');
    }

    public function test_customer_can_place_an_order_with_a_local_delivery_address(): void
    {
        config(['services.napa.url' => null, 'services.napa.key' => null]);
        $this->seed(TanzaniaLocationsSeeder::class);
        $this->seed(TanzaniaLocationsSeeder::class);
        $this->assertDatabaseCount('regions', 31);
        $this->assertDatabaseCount('districts', 150);
        $this->assertDatabaseCount('wards', 4344);

        $customer = Customer::create(['name' => 'Delivery Customer', 'email' => 'delivery@example.com',
            'phone' => '0712345678', 'password' => 'Password123']);
        Passport::actingAs($customer);

        $region = $this->getJson('/api/v1/regions')->assertOk()->json('0.id');
        $district = $this->getJson('/api/v1/districts/'.$region)->assertOk()->json('0.id');
        $ward = $this->getJson('/api/v1/councils/'.$district)->assertOk()->json('0.id');
        $address = $this->postJson('/api/v1/create_shipping', [
            'napa_ward_id' => $ward,
            'street_name' => 'Market Street',
            'street_road_name' => 'Station Road',
            'number' => 'Blue gate',
            'contact_name' => $customer->name,
            'phone_number' => $customer->phone,
        ])->assertOk()->assertJsonPath('address.number', 'Blue gate')->json('address.id');

        $category = ProductCategory::create(['name' => 'Fish']);
        $product = Product::create(['name' => 'Kingfish', 'price' => 2500, 'category_id' => $category->id]);
        $order = $this->postJson('/api/cstmr/orders', [
            'shipping_id' => $address,
            'products' => [['id' => $product->id, 'quantity' => 1]],
        ])->assertOk()->assertJsonPath('shipping_id', $address)->json('id');

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]), 'web')
            ->get(route('orders.index', ['order' => $order]))
            ->assertOk()->assertSee('Blue gate, Station Road, Market Street');

        $this->get(route('customers.index'))->assertOk()
            ->assertSee(route('customers.show', $customer));
        $this->get(route('customers.show', $customer))->assertOk()
            ->assertSee($customer->email)
            ->assertSee('Blue gate, Station Road, Market Street')
            ->assertSee(route('orders.index', ['order' => $order]));
    }
}
