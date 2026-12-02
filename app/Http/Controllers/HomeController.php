<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Payment;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class HomeController extends Controller
{
    private const REPORT_TIMEZONE = 'Africa/Dar_es_Salaam';

    public function __invoke(Request $request): View
    {
        $days = (int) $request->query('days', 7);
        if (! in_array($days, [7, 30, 90], true)) {
            $days = 7;
        }

        $today = now(self::REPORT_TIMEZONE)->startOfDay();
        $firstDay = $today->copy()->subDays($days - 1);
        $tomorrow = $today->copy()->addDay()->utc();
        $todayOrders = Order::query()
            ->where('created_at', '>=', $today->copy()->utc())->where('created_at', '<', $tomorrow);

        return view('home', [
            ...$this->sales($firstDay, $today, 5),
            'days' => $days,
            'firstDay' => $firstDay,
            'today' => $today,
            'todayOrderCount' => (clone $todayOrders)->count(),
            'pendingCount' => (clone $todayOrders)->where('status', 'pending')->count(),
            'orders' => $todayOrders->with('customer:id,name,email,phone')->withCount('products')
                ->latest('created_at')->latest('id')->limit(12)->get(),
        ]);
    }

    public function reports(Request $request): View
    {
        $dates = $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $today = now(self::REPORT_TIMEZONE)->startOfDay();
        $firstDay = isset($dates['from'])
            ? Carbon::parse($dates['from'], self::REPORT_TIMEZONE)->startOfDay()
            : $today->copy()->subDays(29);
        $lastDay = isset($dates['to'])
            ? Carbon::parse($dates['to'], self::REPORT_TIMEZONE)->startOfDay()
            : $today;

        if ($firstDay->diffInDays($lastDay) >= 366) {
            throw ValidationException::withMessages(['to' => 'Choose a date range of 366 days or fewer.']);
        }

        return view('reports', [
            ...$this->sales($firstDay, $lastDay, 25),
            'firstDay' => $firstDay,
            'lastDay' => $lastDay,
        ]);
    }

    private function sales(CarbonInterface $firstDay, CarbonInterface $lastDay, int $productLimit): array
    {
        $payments = Payment::query()->where('status', 'COMPLETED')
            ->where('updated_at', '>=', $firstDay->copy()->utc())
            ->where('updated_at', '<', $lastDay->copy()->addDay()->utc());

        $trend = [];
        for ($day = $firstDay->copy(); $day <= $lastDay; $day->addDay()) {
            $trend[$day->toDateString()] = ['date' => $day->format('d M'), 'cents' => 0, 'payments' => 0];
        }
        foreach ((clone $payments)->select('id', 'amount', 'updated_at')->lazyById() as $payment) {
            $date = $payment->updated_at->copy()->setTimezone(self::REPORT_TIMEZONE)->toDateString();
            $trend[$date]['payments']++;
            $trend[$date]['cents'] += (int) str_replace('.', '', $payment->amount ?? '0.00');
        }

        $paidOrders = (clone $payments)->select('order_id');
        $soldItems = DB::table('order_items')->whereIn('order_id', $paidOrders);
        $topProducts = (clone $soldItems)->join('products', 'products.id', '=', 'order_items.product_id')
            ->select('products.id', 'products.name')
            ->selectRaw('SUM(order_items.quantity) AS quantity')
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('quantity')->orderBy('products.name')->orderBy('products.id')
            ->limit($productLimit)->get();

        return [
            'completedPaymentTotal' => array_sum(array_column($trend, 'cents')) / 100,
            'paidOrderCount' => (clone $payments)->distinct()->count('order_id'),
            'unitsSold' => $soldItems->sum('quantity'),
            'trend' => array_values($trend),
            'topProducts' => $topProducts,
        ];
    }
}
