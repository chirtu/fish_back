@props(['trend', 'total'])

<div class="sales-chart" data-sales-chart="{{ json_encode($trend, JSON_THROW_ON_ERROR) }}">
    <canvas aria-hidden="true"></canvas>
    <output class="sales-chart-tooltip" hidden></output>
    @if($total == 0)
        <p class="sales-chart-empty">No completed payments in this period.</p>
    @endif
</div>

@pushOnce('scripts', 'admin-sales-chart')
    <script defer src="{{ asset('js/admin-sales.js') }}?v={{ filemtime(public_path('js/admin-sales.js')) }}"></script>
@endPushOnce
