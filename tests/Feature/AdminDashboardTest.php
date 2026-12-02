<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Snippe\Snippe;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_summarizes_customer_activity_and_links_to_management_pages(): void
    {
        $this->travelTo('2026-12-02 09:00:00');

        $customer = Customer::create([
            'name' => 'Shop Customer',
            'email' => 'shop@example.com',
            'phone' => '0712345678',
            'password' => 'test-password',
        ]);
        $category = ProductCategory::create(['name' => 'Fresh fish']);
        $product = Product::create(['name' => 'Kingfish', 'price' => 2500, 'category_id' => $category->id]);
        $pending = Order::create(['customer_id' => $customer->id, 'status' => 'pending']);
        $completed = Order::create(['customer_id' => $customer->id, 'status' => 'completed']);
        $pending->products()->attach($product, ['quantity' => 2]);
        $completed->products()->attach($product, ['quantity' => 1.5]);

        $yesterday = Order::create(['customer_id' => $customer->id, 'status' => 'completed']);
        $yesterday->forceFill(['created_at' => '2026-12-01 20:59:59'])->save();
        $pending->forceFill(['created_at' => '2026-12-01 21:00:00'])->save();

        Payment::create([
            'customer_id' => $customer->id,
            'order_id' => $yesterday->id,
            'status' => 'COMPLETED',
            'amount' => 9900,
        ])->forceFill(['updated_at' => '2026-11-24 20:59:59'])->save();

        Payment::create([
            'customer_id' => $customer->id,
            'order_id' => $completed->id,
            'status' => 'COMPLETED',
            'amount' => 2500,
            'transaction_id' => 'payment-completed',
        ]);
        Payment::create([
            'customer_id' => $customer->id,
            'order_id' => $pending->id,
            'status' => 'FAILED',
            'amount' => 5000,
        ]);

        $this->actingAs($customer, 'customer')->get('/home')->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]), 'web');
        $this->get('/home')->assertOk()
            ->assertViewHasAll([
                'todayOrderCount' => 2,
                'pendingCount' => 1,
                'paidOrderCount' => 1,
            ])
            ->assertViewHas('unitsSold', fn ($value) => (float) $value === 1.5)
            ->assertSee('2,500.00')
            ->assertDontSee('5,000.00')
            ->assertDontSee('9,900.00')
            ->assertSee('FH-000001')
            ->assertSee(route('orders.index', ['order' => $pending->id]));

        $this->get(route('reports.index', ['from' => '2026-12-02', 'to' => '2026-12-02']))
            ->assertOk()
            ->assertSee('Daily payments')
            ->assertSee('Kingfish')
            ->assertViewHas('trend', [
                ['date' => '02 Dec', 'cents' => 250000, 'payments' => 1],
            ]);

        $this->from(route('reports.index'))
            ->get(route('reports.index', ['from' => '2026-12-03', 'to' => '2026-12-01']))
            ->assertRedirect(route('reports.index'))->assertSessionHasErrors('to');

        $this->get(route('orders.index', ['status' => 'pending']))->assertOk()
            ->assertSee('Kingfish')
            ->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->all() === [$pending->id]);

        $this->get(route('orders.index', ['order' => 'fh-000001']))
            ->assertOk()->assertSee('FH-000001')
            ->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->all() === [$pending->id]);

        $this->put(route('order.update.status', ['status' => 'confirmed']), ['order' => $pending->id])
            ->assertRedirect(route('orders.index', ['order' => $pending->id]));
        $this->assertSame('confirmed', $pending->refresh()->status);
        $this->assertNotNull($pending->confirmed_at);

        $this->get(route('payments.index'))->assertOk()->assertSee('payment-completed');
    }

    public function test_admin_can_request_and_check_payment_from_an_order(): void
    {
        config(['services.snippe.key' => 'test-key', 'services.snippe.webhook_secret' => null]);
        $customer = Customer::create([
            'name' => 'Shop Customer', 'email' => 'shop@example.com', 'phone' => '0712345678', 'password' => 'test-password',
        ]);
        $category = ProductCategory::create(['name' => 'Fresh fish']);
        $product = Product::create(['name' => 'Kingfish', 'price' => 2500, 'category_id' => $category->id]);
        $order = Order::create(['customer_id' => $customer->id, 'status' => 'pending']);
        $order->products()->attach($product, ['quantity' => 2]);
        $payment = ['reference' => 'manual-test', 'amount' => ['currency' => 'TZS', 'value' => 5000], 'status' => 'pending'];

        $sdk = $this->partialMock(Snippe::class);
        $sdk->shouldReceive('request')->withArgs(fn ($method, $path, $body, $headers) => $method === 'POST' &&
            $path === '/payments' && $body['details']['amount'] === 5000 && $body['phone_number'] === '255712345678'
        )->once()->andReturn(['data' => $payment]);
        $sdk->shouldReceive('request')->with('GET', '/payments/manual-test')->once()
            ->andReturn(['data' => [...$payment, 'status' => 'completed']]);

        $request = route('orders.payment.request', $order);
        $show = route('orders.show', $order);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_USER]), 'web')
            ->post($request, ['phone_number' => '0712345678'])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]), 'web');
        $this->get($show)->assertOk()->assertSee('Send payment request');
        $this->post($request, ['phone_number' => '0712345678', 'amount' => 1])->assertRedirect($show);
        $this->get($show)->assertOk()->assertSee('Check payment status');
        $this->post(route('orders.payment.status', $order))->assertRedirect($show);
        $this->get($show)->assertOk()->assertSee('Paid')->assertDontSee('Send payment request');
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'status' => 'COMPLETED', 'amount' => 5000]);
    }

    public function test_only_admin_role_can_log_in_and_access_management_routes(): void
    {
        $user = User::factory()->create()->refresh();
        $this->assertSame(User::ROLE_USER, $user->role);

        $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');
        $this->assertGuest('web');

        $this->actingAs($user, 'web')->get('/home')->assertForbidden();
        $this->get('/products')->assertForbidden();
        $this->get('/reports')->assertForbidden();
        $this->post('/users', ['role' => 'admin'])->assertForbidden();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_admin_can_create_users_with_valid_roles_from_the_dashboard(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]), 'web');
        $details = [
            'name' => 'Second admin',
            'email' => 'second-admin@example.com',
            'password' => 'example-password',
        ];

        $this->get('/users')->assertOk()->assertSee('Add user');
        $this->from('/users')->post('/users', $details + ['role' => 'unknown'])
            ->assertRedirect('/users')
            ->assertSessionHasErrors('role');

        $this->post('/users', $details + ['role' => User::ROLE_ADMIN])->assertRedirect('/users');
        $this->assertDatabaseHas('users', ['email' => $details['email'], 'role' => User::ROLE_ADMIN]);

        $this->post('/users', [...$details, 'email' => 'ordinary@example.com'])->assertRedirect('/users');
        $this->assertDatabaseHas('users', ['email' => 'ordinary@example.com', 'role' => User::ROLE_USER]);
    }
}
