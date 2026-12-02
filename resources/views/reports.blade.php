@extends('layouts.app')

@section('title', 'Sales reports')

@section('content')
    <div class="admin-heading sales-heading">
        <div>
            <h1>Sales reports</h1>
            <p>Review completed payments and quantities sold in East Africa Time.</p>
        </div>
    </div>

    <section class="admin-panel sales-panel sales-report-filter" aria-label="Report period">
        <form class="sales-date-form" action="{{ route('reports.index') }}" method="GET">
            <label>From <input type="date" name="from" value="{{ old('from', $firstDay->toDateString()) }}" required></label>
            <label>To <input type="date" name="to" value="{{ old('to', $lastDay->toDateString()) }}" required></label>
            <button class="admin-button" type="submit">Apply dates</button>
            <a class="sales-secondary-button" href="{{ route('reports.index') }}">Reset</a>
        </form>
        @if($errors->hasAny(['from', 'to']))
            <p class="sales-filter-error" role="alert">{{ $errors->first('from') ?: $errors->first('to') }}</p>
        @endif
    </section>

    <div class="admin-metrics sales-metrics sales-report-metrics">
        <div class="admin-metric sales-metric">
            <span><span class="sales-metric-icon sales-purple"><x-admin.icon name="circle-dollar-sign" /></span> Paid sales</span>
            <strong><small>TZS</small> {{ number_format($completedPaymentTotal, 2) }}</strong>
        </div>
        <div class="admin-metric sales-metric">
            <span><span class="sales-metric-icon sales-blue"><x-admin.icon name="shopping-bag" /></span> Paid orders</span>
            <strong>{{ number_format($paidOrderCount) }}</strong>
        </div>
        <div class="admin-metric sales-metric">
            <span><span class="sales-metric-icon sales-green"><x-admin.icon name="boxes" /></span> Units sold</span>
            <strong>{{ rtrim(rtrim(number_format($unitsSold, 2), '0'), '.') }}</strong>
        </div>
    </div>

    <section class="admin-panel sales-panel sales-report-chart" aria-labelledby="report-trend">
        <div class="admin-panel-heading sales-panel-heading">
            <div>
                <h2 id="report-trend">Paid sales over time</h2>
                <p>{{ $firstDay->format('d M Y') }} – {{ $lastDay->format('d M Y') }}</p>
            </div>
        </div>
        <x-admin.sales-chart :trend="$trend" :total="$completedPaymentTotal" />
    </section>

    <div class="sales-insights sales-report-breakdowns">
        <section class="admin-panel sales-panel" aria-labelledby="daily-payments">
            <div class="admin-panel-heading sales-panel-heading">
                <h2 id="daily-payments">Daily payments</h2>
            </div>
            <div class="admin-table-wrap sales-report-table">
                <table class="admin-table">
                    <thead><tr><th scope="col">Date</th><th scope="col">Payments</th><th scope="col">Amount (TZS)</th></tr></thead>
                    <tbody>
                        @foreach(array_reverse($trend) as $day)
                            <tr>
                                <td>{{ $day['date'] }}</td>
                                <td>{{ number_format($day['payments']) }}</td>
                                <td>{{ number_format($day['cents'] / 100, 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="admin-panel sales-panel" aria-labelledby="product-sales">
            <div class="admin-panel-heading sales-panel-heading">
                <div><h2 id="product-sales">Sales by fish</h2><p>Top 25 products by units on paid orders</p></div>
            </div>
            <div class="admin-table-wrap sales-report-table">
                <table class="admin-table">
                    <thead><tr><th scope="col">Product</th><th scope="col">Units sold</th></tr></thead>
                    <tbody>
                        @forelse($topProducts as $product)
                            <tr>
                                <td><a href="{{ route('products.show', $product->id) }}">{{ $product->name }}</a></td>
                                <td>{{ rtrim(rtrim(number_format($product->quantity, 2), '0'), '.') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="2" class="admin-empty">No paid items in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
