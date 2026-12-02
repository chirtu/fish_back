@extends('layouts.base')

@push('styles')
    <script>
        try {
            if (localStorage.getItem('fish-happy-admin-theme') === 'dark') {
                document.documentElement.dataset.adminTheme = 'dark';
            }
        } catch {}
    </script>
    <link rel="stylesheet" href="{{ asset('css/admin.css') }}?v={{ filemtime(public_path('css/admin.css')) }}">
@endpush

@section('body')
    <div class="admin-shell">
        <aside class="admin-sidebar" id="admin-sidebar">
            <div class="admin-sidebar-inner">
                <a class="admin-brand" href="{{ route('home') }}">
                    <span class="admin-brand-mark" aria-hidden="true"><x-admin.icon name="chart-line" /></span>
                    Fish Happy
                </a>
                @include('layouts.admin-navigation')
            </div>
        </aside>

        <div class="admin-workspace">
            <header class="admin-topbar">
                <div class="admin-wrap admin-topbar-inner">
                    <div class="admin-topbar-group">
                        <button type="button" class="admin-icon-button" id="admin-menu-toggle"
                                aria-controls="admin-sidebar" aria-expanded="true" aria-label="Toggle navigation" title="Toggle navigation">
                            <x-admin.icon name="menu" />
                        </button>
                        <span class="admin-workspace-label">Fish Happy Admin</span>
                    </div>
                    <div class="admin-topbar-group">
                        <button type="button" class="admin-icon-button" id="admin-theme-toggle"
                                aria-pressed="false" aria-label="Dark mode" title="Dark mode">
                            <span class="admin-icon-moon"><x-admin.icon name="moon" /></span>
                            <span class="admin-icon-sun" hidden><x-admin.icon name="sun" /></span>
                        </button>
                        <button type="button" class="admin-icon-button" id="admin-fullscreen-toggle" hidden
                                aria-pressed="false" aria-label="Full screen" title="Full screen">
                            <span class="admin-icon-expand"><x-admin.icon name="fullscreen" /></span>
                            <span class="admin-icon-exit" hidden><x-admin.icon name="fullscreen-exit" /></span>
                        </button>
                        <div class="admin-account" title="{{ auth('web')->user()?->name }}">
                            <span class="admin-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr(auth('web')->user()?->name ?? 'A', 0, 1)) }}</span>
                            <span class="admin-account-name">{{ auth('web')->user()?->name }}</span>
                        </div>
                    </div>
                </div>
            </header>

            <main class="admin-wrap admin-main">
                @yield('content')
            </main>
        </div>
    </div>

    <dialog class="admin-drawer" id="admin-menu" aria-labelledby="admin-menu-title">
        <div class="admin-sidebar-inner">
            <div class="admin-drawer-heading">
                <h2 class="admin-brand" id="admin-menu-title">Fish Happy</h2>
                <form method="dialog">
                    <button class="admin-drawer-close" type="submit" autofocus>Close</button>
                </form>
            </div>
            @include('layouts.admin-navigation')
        </div>
    </dialog>

@endsection

@push('scripts')
    <script defer src="{{ asset('js/admin-workspace.js') }}?v={{ filemtime(public_path('js/admin-workspace.js')) }}"></script>
@endpush
