<?php

use App\Http\Controllers\Api\PaymentsController;
use App\Models\Payment;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Symfony\Component\HttpKernel\Exception\HttpException;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('snippe:reconcile', function (PaymentsController $payments): int {
    if (! config('services.snippe.key')) {
        $this->warn('Snippe API key is missing.');

        return 1;
    }

    $pending = Payment::query()->whereIn('payment_method', ['SNIPPE_MOBILE', 'SNIPPE'])
        ->where('status', 'PENDING')->whereNotNull('tracking_id')
        ->orderBy('updated_at')->orderBy('id')->limit(25)->get();

    foreach ($pending as $payment) {
        try {
            $payments->reconcilePendingPayment($payment);
        } catch (HttpException $failure) {
            Log::warning('Snippe reconciliation could not verify a payment.', [
                'payment_id' => $payment->id,
                'status' => $failure->getStatusCode(),
            ]);
        } finally {
            Payment::whereKey($payment->id)->where('status', 'PENDING')->touch();
        }
    }

    return 0;
})->purpose('Verify pending Fish Happy payments with Snippe');

Schedule::command('snippe:reconcile')->everyMinute()->withoutOverlapping(15)
    ->when(fn () => filled(config('services.snippe.key')));
