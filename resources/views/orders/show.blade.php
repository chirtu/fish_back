@extends('layouts.app')

@section('title', $order->reference())

@section('content')
    <div class="admin-heading sales-heading">
        <div>
            <h1>Order {{ $order->reference() }}</h1>
            <p>{{ $order->customer->name }} · {{ ucfirst($order->status) }}</p>
        </div>
        <a class="sales-secondary-button" href="{{ route('orders.index') }}">All orders</a>
    </div>

    @if(session('payment_notice'))
        <p class="admin-notice" role="status">{{ session('payment_notice') }}</p>
    @endif

    <div class="sales-insights">
        <section class="admin-panel" aria-labelledby="order-items">
            <div class="admin-panel-heading"><h2 id="order-items">Items</h2></div>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th scope="col">Product</th><th scope="col">Quantity</th><th scope="col">Amount (TZS)</th></tr></thead>
                    <tbody>
                        @forelse($order->products as $product)
                            <tr>
                                <td>{{ $product->name }}</td>
                                <td>{{ $product->pivot->quantity }}</td>
                                <td>{{ number_format($product->price * $product->pivot->quantity, 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="admin-empty">This order has no items.</td></tr>
                        @endforelse
                    </tbody>
                    <tfoot><tr><th scope="row" colspan="2">Total</th><td><strong>{{ number_format($amount, 2) }}</strong></td></tr></tfoot>
                </table>
            </div>
        </section>

        <section class="admin-panel" aria-labelledby="order-payment">
            <div class="admin-panel-heading">
                <h2 id="order-payment">Snippe Mobile Money</h2>
                <span class="admin-status" data-status="{{ strtolower($paymentStatus ?? 'unpaid') }}">
                    {{ $paymentStatus === 'COMPLETED' ? 'Paid' : ucfirst(strtolower($paymentStatus ?? 'Unpaid')) }}
                </span>
            </div>

            <div class="admin-payment-actions">
                @error('payment')
                    <p class="sales-filter-error" role="alert">{{ $message }}</p>
                @enderror

                @if($canPay && $paymentStatus !== 'PENDING')
                    <form method="POST" action="{{ route('orders.payment.request', $order) }}" class="sales-date-form">
                        @csrf
                        <label for="payment-phone">Mobile Money number
                            <input id="payment-phone" name="phone_number" type="tel" autocomplete="tel" placeholder="07XXXXXXXX"
                                   maxlength="40" value="{{ is_string(old('phone_number')) ? old('phone_number') : '' }}" required>
                        </label>
                        <button class="admin-button" type="submit">Send payment request</button>
                    </form>
                    @error('phone_number')
                        <p class="sales-filter-error" role="alert">{{ $message }}</p>
                    @enderror
                    <p>Use a number you can approve on M-Pesa, Airtel Money or Mixx by Yas. Snippe sends a real payment prompt.</p>
                @endif

                @if($paymentStatus === 'PENDING')
                    <p>Approve the request on the phone, then check the payment status.</p>
                    <form method="POST" action="{{ route('orders.payment.status', $order) }}">
                        @csrf
                        <button class="sales-secondary-button" type="submit">Check payment status</button>
                    </form>
                @endif
            </div>
        </section>
    </div>
@endsection
