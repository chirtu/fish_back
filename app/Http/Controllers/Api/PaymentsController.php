<?php

namespace App\Http\Controllers\Api;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Snippe\Snippe;
use Snippe\SnippeException;

class PaymentsController
{
    private const MOBILE_METHOD = 'SNIPPE_MOBILE';

    public function __invoke(Request $request, Order $order): JsonResponse
    {
        $customer = $request->user();
        abort_unless($order->customer_id === $customer->id, 404);
        abort_unless(in_array($order->status, ['pending', 'confirmed'], true), 409, 'This order cannot be paid.');

        abort_unless(config('services.snippe.key'), 503, 'Payment is not configured.');

        $lock = Cache::lock("payment:order:{$order->id}", 45);
        abort_unless($lock->get(), 409, 'A payment request is in progress.');

        try {
            $payments = Payment::where('order_id', $order->id);
            abort_if((clone $payments)->where('status', 'COMPLETED')->exists(), 409, 'This order is already paid.');

            $this->ensureNoOpenPayment($order, self::MOBILE_METHOD);
            $payment = (clone $payments)->where('payment_method', 'SNIPPE')
                ->whereIn('status', ['NEW', 'PENDING'])->latest('id')->first();

            if ($payment?->tracking_id) {
                $status = $this->refreshPayment($payment);
                abort_if($status === 'COMPLETED', 409, 'This order is already paid.');
                if ($status === 'PENDING') {
                    return response()->json(['url' => $payment->redirect_url]);
                }

                $payment = null;
            }

            $payment ??= $this->newPayment($order, 'SNIPPE');

            $session = $this->request('POST', 'api/v1/sessions', [
                'amount' => (int) $payment->amount,
                'currency' => 'TZS',
                'allowed_methods' => ['mobile_money'],
                'description' => "Fish Happy order #{$order->id}",
                'redirect_url' => route('payments.snippe.callback', ['reference' => $payment->transaction_id]),
                ...(config('services.snippe.webhook_secret')
                    ? ['webhook_url' => route('payments.snippe.webhook')]
                    : []),
                'metadata' => ['order_id' => (string) $order->id],
            ], $payment->transaction_id);

            $url = $session['checkout_url'] ?? '';
            $reference = $session['reference'] ?? '';
            abort_unless(is_string($url) && filter_var($url, FILTER_VALIDATE_URL) &&
                parse_url($url, PHP_URL_SCHEME) === 'https' &&
                is_string($reference) && $reference !== '', 502, 'Snippe did not return a checkout link.');

            $payment->update(['tracking_id' => $reference, 'status' => 'PENDING', 'redirect_url' => $url]);

            return response()->json(['url' => $url]);
        } finally {
            $lock->release();
        }
    }

    public function startMobile(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->customer_id === $request->user()->id, 404);

        return $this->startMobileForOrder($request, $order);
    }

    public function startMobileForOrder(Request $request, Order $order): JsonResponse
    {
        $customer = $order->customer;
        abort_unless(in_array($order->status, ['pending', 'confirmed'], true), 409, 'This order cannot be paid.');
        abort_unless(config('services.snippe.key'), 503, 'Payment is not configured.');

        $request->validate(['phone_number' => ['required', 'string', 'max:40']]);
        $phone = preg_replace('/[\s-]+/', '', $request->string('phone_number')->toString());
        $request->merge(['phone_number' => $phone]);
        $request->validate(['phone_number' => ['required', 'regex:/^(?:0|\+?255)[67][0-9]{8}$/D']]);

        $lock = Cache::lock("payment:order:{$order->id}", 45);
        abort_unless($lock->get(), 409, 'A payment request is in progress.');

        try {
            $this->ensureNoOpenPayment($order, 'SNIPPE');
            abort_if($order->completedPayments()->exists(), 409, 'This order is already paid.');

            $payment = $this->latestMobilePayment($order);
            if ($payment?->tracking_id) {
                $this->refreshMobilePayment($payment);
                if (in_array($payment->status, ['PENDING', 'COMPLETED'], true)) {
                    return $this->mobileResponse($payment);
                }
            }

            if ($payment?->status !== 'NEW') {
                $payment = $this->newPayment($order, self::MOBILE_METHOD);
            }
            abort_if($payment->created_at->lte(now()->subHours(23)), 409, 'An earlier request needs reconciliation before a new payment can be sent.');

            [$firstName, $lastName] = array_pad(preg_split('/\s+/', trim($customer->name), 2), 2, '');
            try {
                $builder = app(Snippe::class)->mobileMoney((int) $payment->amount, $phone)
                    ->customer($firstName, $customer->email, $lastName ?: $firstName);
                if (config('services.snippe.webhook_secret')) {
                    $builder->webhook(route('payments.snippe.webhook'));
                }
                $remote = $builder->metadata(['order_id' => (string) $order->id, 'payment_id' => $payment->transaction_id])
                    ->idempotencyKey(substr(hash('sha256', $payment->transaction_id), 0, 30))
                    ->send();
            } catch (SnippeException $failure) {
                $this->logMobileFailure('create', $payment, $failure);
                abort(502, 'Snippe could not send the payment request.');
            }

            $this->applyMobilePayment($payment, $remote->toArray());

            return $this->mobileResponse($payment, 201);
        } finally {
            $lock->release();
        }
    }

    public function mobileStatus(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->customer_id === $request->user()->id, 404);

        return $this->mobileStatusForOrder($order);
    }

    public function mobileStatusForOrder(Order $order): JsonResponse
    {
        $payment = $this->latestMobilePayment($order);
        if ($payment && $payment->status === 'PENDING') {
            $this->refreshMobilePayment($payment);
        }

        return $this->mobileResponse($payment, paid: $order->completedPayments()->exists());
    }

    public function history(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->customer_id === $request->user()->id, 404);

        $payments = Payment::where('order_id', $order->id)->latest('id')->paginate(20);
        $payments->through(fn (Payment $payment) => [
            'reference' => $payment->transaction_id,
            'method' => $payment->payment_method,
            'status' => strtolower($payment->status ?? 'unknown'),
            'amount' => $payment->amount,
            'currency' => 'TZS',
            'created_at' => $payment->created_at,
            'updated_at' => $payment->updated_at,
        ]);

        return response()->json($payments);
    }

    private function latestMobilePayment(Order $order): ?Payment
    {
        return Payment::where('order_id', $order->id)->where('payment_method', self::MOBILE_METHOD)->latest('id')->first();
    }

    private function mobileResponse(?Payment $payment, int $code = 200, bool $paid = false): JsonResponse
    {
        return response()->json([
            'reference' => $payment?->transaction_id,
            'status' => $paid ? 'completed' : strtolower($payment?->status ?? 'unpaid'),
            'amount' => $payment ? (int) $payment->amount : null,
            'currency' => 'TZS',
        ], $code);
    }

    private function newPayment(Order $order, string $method): Payment
    {
        $amount = round($order->products->sum(fn ($product) => $product->price * $product->pivot->quantity), 2);
        abort_unless($amount >= 500 && $amount <= 999999 && floor($amount) === $amount, 422, 'The order total must be between TSh 500 and TSh 999,999 in whole shillings.');

        return Payment::create([
            'customer_id' => $order->customer_id,
            'order_id' => $order->id,
            'transaction_id' => Str::uuid()->toString(),
            'status' => 'NEW',
            'payment_method' => $method,
            'amount' => $amount,
        ]);
    }

    private function ensureNoOpenPayment(Order $order, string $method): void
    {
        $active = Payment::where('order_id', $order->id)->where('payment_method', $method)
            ->whereIn('status', ['NEW', 'PENDING'])->latest('id')->first();
        if (! $active) {
            return;
        }

        $this->reconcilePendingPayment($active);
        abort_if(in_array($active->status, ['NEW', 'PENDING', 'COMPLETED'], true), 409, 'This order has an existing payment.');
    }

    public function reconcilePendingPayment(Payment $payment): void
    {
        if ($payment->payment_method === self::MOBILE_METHOD) {
            $this->refreshMobilePayment($payment);
        } else {
            $this->refreshPayment($payment);
        }
    }

    private function refreshMobilePayment(Payment $payment): void
    {
        if ($payment->tracking_id && $payment->status === 'PENDING') {
            try {
                $remote = app(Snippe::class)->find(rawurlencode($payment->tracking_id));
            } catch (SnippeException $failure) {
                $this->logMobileFailure('status', $payment, $failure);
                abort(502, 'Snippe could not confirm the payment status.');
            }

            $this->applyMobilePayment($payment, $remote->toArray());
        }
    }

    private function logMobileFailure(string $operation, Payment $payment, SnippeException $failure): void
    {
        $code = $failure->getResponse()['error_code'] ?? null;
        Log::warning('Snippe Mobile Money request failed.', [
            'operation' => $operation,
            'order_id' => $payment->order_id,
            'payment_id' => $payment->id,
            'provider_status' => $failure->getCode(),
            'provider_code' => is_string($code) && preg_match('/\A[a-zA-Z_-][a-zA-Z0-9_-]{0,39}\z/', $code) ? $code : null,
        ]);
    }

    private function applyMobilePayment(Payment $payment, array $remote): void
    {
        $reference = $remote['reference'] ?? null;
        abort_unless(is_string($reference) && $reference !== '' && strlen($reference) <= 255 &&
            (! $payment->tracking_id || $payment->tracking_id === $reference) &&
            data_get($remote, 'amount.currency') === 'TZS' &&
            data_get($remote, 'amount.value') === (int) $payment->amount, 502, 'Snippe payment does not match the order.');

        $status = match ($remote['status'] ?? null) {
            'pending' => 'PENDING',
            'completed' => 'COMPLETED',
            'failed' => 'FAILED',
            'expired' => 'EXPIRED',
            'voided', 'cancelled' => 'CANCELLED',
            default => abort(502, 'Unknown Snippe payment status.'),
        };

        $update = Payment::whereKey($payment->id)
            ->where(fn ($query) => $query->whereNull('tracking_id')->orWhere('tracking_id', $reference));
        if ($status === 'COMPLETED') {
            $update->where('status', '!=', 'COMPLETED');
        } else {
            $update->whereIn('status', ['NEW', 'PENDING']);
        }
        $update->update(['tracking_id' => $reference, 'status' => $status]);
        $payment->refresh();
    }

    public function callback(string $reference): View
    {
        $payment = Payment::where('payment_method', 'SNIPPE')->where('transaction_id', $reference)->firstOrFail();

        return view('payments.result', ['status' => $this->refreshPayment($payment)]);
    }

    public function webhook(Request $request): JsonResponse
    {
        $secret = config('services.snippe.webhook_secret');
        abort_unless($secret, 503, 'Payment is not configured.');

        $timestamp = $request->header('X-Webhook-Timestamp', '');
        $signature = $request->header('X-Webhook-Signature', '');
        abort_unless(ctype_digit($timestamp) && abs(now()->timestamp - (int) $timestamp) <= 300 &&
            hash_equals(hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret), $signature), 401, 'Invalid Snippe signature.');

        $type = $request->input('type');
        if (! $request->filled('data.session_reference') &&
            in_array($type, ['payment.completed', 'payment.failed', 'payment.expired', 'payment.voided'], true)) {
            $data = $request->validate([
                'data.reference' => ['required', 'string', 'max:255'],
                'data.metadata.payment_id' => ['nullable', 'uuid'],
            ])['data'];
            $payments = Payment::where('payment_method', self::MOBILE_METHOD);
            $payment = (clone $payments)->where('tracking_id', $data['reference'])->first();
            if (! $payment && isset($data['metadata']['payment_id'])) {
                $payment = $payments->where('transaction_id', $data['metadata']['payment_id'])->first();
            }
            if ($payment) {
                $this->applyMobilePayment($payment, $request->input('data'));
            }

            return response()->json(['received' => true]);
        }

        if ($request->input('type') === 'payment.completed') {
            $data = $request->validate([
                'data.session_reference' => ['required', 'string', 'max:255'],
                'data.status' => ['required', 'in:completed'],
                'data.amount.value' => ['required', 'integer'],
                'data.amount.currency' => ['required', 'in:TZS'],
            ]);

            $payment = Payment::where('payment_method', 'SNIPPE')
                ->where('tracking_id', $data['data']['session_reference'])->firstOrFail();
            abort_unless((int) $data['data']['amount']['value'] === (int) $payment->amount, 422, 'Payment amount mismatch.');
            Payment::whereKey($payment->id)->where('status', '!=', 'COMPLETED')->update(['status' => 'COMPLETED']);
        }

        return response()->json(['received' => true]);
    }

    private function refreshPayment(Payment $payment): string
    {
        if ($payment->status === 'COMPLETED' || ! $payment->tracking_id) {
            return $payment->status;
        }

        $session = $this->request('GET', 'api/v1/sessions/'.rawurlencode($payment->tracking_id));
        abort_unless(($session['reference'] ?? null) === $payment->tracking_id &&
            ($session['currency'] ?? null) === 'TZS' &&
            is_int($session['amount'] ?? null) &&
            $session['amount'] === (int) $payment->amount, 502, 'Snippe session does not match the order payment.');

        $status = match ($session['status'] ?? null) {
            'pending', 'active' => 'PENDING',
            'completed' => 'COMPLETED',
            'expired' => 'EXPIRED',
            'cancelled' => 'CANCELLED',
            default => abort(502, 'Unknown Snippe session status.'),
        };

        if ($status !== 'PENDING') {
            Payment::whereKey($payment->id)->where('status', '!=', 'COMPLETED')->update(['status' => $status]);
        }

        return $payment->refresh()->status;
    }

    private function request(string $method, string $path, array $data = [], ?string $idempotencyKey = null): array
    {
        $key = config('services.snippe.key');
        abort_unless($key, 503, 'Payment is not configured.');

        try {
            $client = Http::baseUrl(rtrim(config('services.snippe.url'), '/'))
                ->withToken($key)->acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(12);
            $response = $method === 'POST'
                ? $client->withHeaders(['Idempotency-Key' => $idempotencyKey])->post($path, $data)
                : $client->get($path);
        } catch (ConnectionException) {
            abort(502, 'Could not connect to Snippe.');
        }

        $session = $response->json('data');
        abort_unless($response->successful() && is_array($session), 502, 'Snippe could not complete the request.');

        return $session;
    }
}
