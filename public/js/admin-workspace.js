(() => {
    const root = document.documentElement;
    const shell = document.querySelector('.admin-shell');
    const menu = document.getElementById('admin-menu-toggle');
    const drawer = document.getElementById('admin-menu');
    const theme = document.getElementById('admin-theme-toggle');
    const fullscreen = document.getElementById('admin-fullscreen-toggle');
    const desktop = window.matchMedia('(min-width: 48rem)');

    function updateMenu() {
        if (desktop.matches && drawer.open) drawer.close();
        menu.setAttribute('aria-controls', desktop.matches ? 'admin-sidebar' : 'admin-menu');
        if (desktop.matches) {
            menu.removeAttribute('aria-haspopup');
        } else {
            menu.setAttribute('aria-haspopup', 'dialog');
        }
        menu.setAttribute('aria-expanded', String(desktop.matches
            ? !shell.classList.contains('admin-sidebar-collapsed') : drawer.open));
    }

    menu.addEventListener('click', () => {
        if (desktop.matches) {
            shell.classList.toggle('admin-sidebar-collapsed');
        } else {
            drawer.showModal();
        }
        updateMenu();
    });
    drawer.addEventListener('close', updateMenu);
    drawer.addEventListener('click', (event) => {
        if (event.target === drawer) drawer.close();
    });
    desktop.addEventListener('change', updateMenu);
    updateMenu();

    function updateTheme() {
        const dark = root.dataset.adminTheme === 'dark';
        theme.setAttribute('aria-pressed', String(dark));
        theme.querySelector('.admin-icon-moon').hidden = dark;
        theme.querySelector('.admin-icon-sun').hidden = !dark;
    }

    theme.addEventListener('click', () => {
        root.dataset.adminTheme = root.dataset.adminTheme === 'dark' ? 'light' : 'dark';
        try {
            localStorage.setItem('fish-happy-admin-theme', root.dataset.adminTheme);
        } catch {}
        updateTheme();
        document.dispatchEvent(new Event('admin-theme-change'));
    });
    updateTheme();

    if (document.fullscreenEnabled && root.requestFullscreen && document.exitFullscreen) {
        fullscreen.hidden = false;
        document.addEventListener('fullscreenchange', () => {
            const active = Boolean(document.fullscreenElement);
            fullscreen.setAttribute('aria-pressed', String(active));
            fullscreen.querySelector('.admin-icon-expand').hidden = active;
            fullscreen.querySelector('.admin-icon-exit').hidden = !active;
        });
        fullscreen.addEventListener('click', async () => {
            try {
                if (document.fullscreenElement) {
                    await document.exitFullscreen();
                } else {
                    await root.requestFullscreen();
                }
            } catch {
                fullscreen.hidden = true;
            }
        });
    }
})();
