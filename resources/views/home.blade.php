@extends('layouts.app')

@section('title', 'Fish sales dashboard')

@section('content')
    <div class="admin-heading sales-heading">
        <div>
            <h1>Fish sales dashboard</h1>
            <p>{{ $firstDay->format('d M') }} – {{ $today->format('d M Y') }} · East Africa Time</p>
        </div>
        <div class="sales-heading-actions">
            <a class="sales-secondary-button" href="{{ route('reports.index') }}">View reports</a>
            <a class="admin-button" href="{{ route('products.create') }}">Add product</a>
        </div>
    </div>

    <div class="admin-metrics sales-metrics">
        <a class="admin-metric sales-metric" href="{{ route('payments.index') }}">
            <span><span class="sales-metric-icon sales-teal"><x-admin.icon name="circle-dollar-sign" /></span> Paid sales</span>
            <strong><small>TZS</small> {{ number_format($completedPaymentTotal, 2) }}</strong>
            <span class="sales-metric-note">Completed payments · {{ $days }} days</span>
        </a>
        <a class="admin-metric sales-metric" href="{{ route('orders.index') }}">
            <span><span class="sales-metric-icon sales-blue"><x-admin.icon name="shopping-bag" /></span> Paid orders</span>
            <strong>{{ number_format($paidOrderCount) }}</strong>
            <span class="sales-metric-note">Distinct orders · {{ $days }} days</span>
        </a>
        <a class="admin-metric sales-metric" href="{{ route('products.index') }}">
            <span><span class="sales-metric-icon sales-green"><x-admin.icon name="boxes" /></span> Units sold</span>
            <strong>{{ rtrim(rtrim(number_format($unitsSold, 2), '0'), '.') }}</strong>
            <span class="sales-metric-note">Quantity on paid orders · {{ $days }} days</span>
        </a>
        <a class="admin-metric sales-metric" href="{{ route('orders.index', ['status' => 'pending']) }}">
            <span><span class="sales-metric-icon sales-amber"><x-admin.icon name="list-todo" /></span> Pending today</span>
            <strong>{{ number_format($pendingCount) }}</strong>
            <span class="sales-metric-note">Of {{ number_format($todayOrderCount) }} orders placed today</span>
        </a>
    </div>

    <div class="sales-insights">
        <section class="admin-panel sales-panel" aria-labelledby="paid-sales">
            <div class="admin-panel-heading sales-panel-heading">
                <div>
                    <h2 id="paid-sales">Paid sales over time</h2>
                    <p>Completed payments in TZS</p>
                </div>
                <nav class="sales-period" aria-label="Sales reporting period">
                    @foreach([7, 30, 90] as $period)
                        <a href="{{ route('home', ['days' => $period]) }}" @if($days === $period) aria-current="true" @endif>{{ $period }} days</a>
                    @endforeach
                </nav>
            </div>
            <x-admin.sales-chart :trend="$trend" :total="$completedPaymentTotal" />
            <details class="sales-chart-details">
                <summary>Daily totals</summary>
                <dl>
                    @foreach($trend as $day)
                        <div><dt>{{ $day['date'] }}</dt><dd>TZS {{ number_format($day['cents'] / 100, 2) }}</dd></div>
                    @endforeach
                </dl>
            </details>
        </section>

        <section class="admin-panel sales-panel" aria-labelledby="top-fish">
            <div class="admin-panel-heading sales-panel-heading">
                <div>
                    <h2 id="top-fish">Top-selling fish</h2>
                    <p>Units on paid orders</p>
                </div>
            </div>
            <ol class="sales-ranking">
                @forelse($topProducts as $product)
                    <li>
                        <div><a href="{{ route('products.show', $product->id) }}">{{ $product->name }}</a>
                            <strong>{{ rtrim(rtrim(number_format($product->quantity, 2), '0'), '.') }}</strong></div>
                        <span class="sales-rank-track" aria-hidden="true">
                            <span style="width: {{ $topProducts[0]->quantity > 0 ? max(0, $product->quantity / $topProducts[0]->quantity * 100) : 0 }}%"></span>
                        </span>
                    </li>
                @empty
                    <li class="sales-ranking-empty">Top products will appear after the first paid order.</li>
                @endforelse
            </ol>
        </section>
    </div>

    <section class="admin-panel sales-panel sales-orders" aria-labelledby="today-orders">
        <div class="admin-panel-heading sales-panel-heading">
            <div>
                <h2 id="today-orders">Today’s orders</h2>
                <p>{{ $today->format('d M Y') }} · {{ number_format($todayOrderCount) }} {{ Str::plural('order', $todayOrderCount) }}</p>
            </div>
            <a href="{{ route('orders.index') }}">All orders</a>
        </div>
        <div class="admin-table-wrap">
            <table class="admin-table" aria-labelledby="today-orders">
                <thead>
                    <tr><th scope="col">Order</th><th scope="col">Customer</th><th scope="col">Status</th><th scope="col">Products</th><th scope="col">Actions</th></tr>
                </thead>
                <tbody>
                    @forelse($orders as $order)
                        <tr>
                            <td>
                                <a class="admin-order-code" href="{{ route('orders.index', ['order' => $order->id]) }}">{{ $order->reference() }}</a>
                                <time class="admin-order-meta" datetime="{{ $order->created_at->toIso8601String() }}">{{ $order->created_at->copy()->setTimezone($today->timezone)->format('H:i') }}</time>
                            </td>
                            <td>
                                <a href="{{ route('customers.show', $order->customer_id) }}">{{ $order->customer->name }}</a>
                                <span class="admin-order-meta admin-order-contact">{{ $order->customer->phone }} · {{ $order->customer->email }}</span>
                            </td>
                            <td><span class="admin-status" data-status="{{ $order->status }}">{{ ucfirst($order->status) }}</span></td>
                            <td>{{ number_format($order->products_count) }}</td>
                            <td>
                                <div class="sales-order-actions">
                                    <a class="sales-view-order" href="{{ route('orders.show', $order) }}">View</a>
                                    @if($order->status === 'pending')
                                        <form method="POST" action="{{ route('order.update.status', ['status' => 'confirmed']) }}">
                                            @csrf
                                            @method('PUT')
                                            <input type="hidden" name="order" value="{{ $order->id }}">
                                            <button type="submit">Confirm</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="admin-empty">No orders placed today.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

@endsection
