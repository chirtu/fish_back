<nav class="admin-nav" aria-label="Admin navigation">
    @foreach([
        ['home', 'home', 'Dashboard', 'layout-dashboard'],
        ['reports.index', 'reports.*', 'Reports', 'chart-line'],
        ['orders.index', 'orders.*', 'Orders', 'shopping-bag'],
        ['products.index', 'products.*', 'Products', 'package'],
        ['productCategories.index', 'productCategories.*', 'Categories', 'tag'],
        ['payments.index', 'payments.*', 'Payments', 'circle-dollar-sign'],
        ['customers.index', 'customers.*', 'Customers', 'contact'],
        ['users.index', 'users.*', 'Users', 'user'],
    ] as [$route, $pattern, $label, $icon])
        <a href="{{ route($route) }}" @if(request()->routeIs($pattern)) aria-current="page" @endif>
            <x-admin.icon :name="$icon" /> {{ $label }}
        </a>
    @endforeach
</nav>

<form action="{{ route('logout') }}" method="POST" class="admin-sidebar-footer">
    @csrf
    <button class="admin-signout" type="submit"><x-admin.icon name="log-out" /> Sign out</button>
</form>
