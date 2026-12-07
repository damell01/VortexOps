<?php

namespace App\Providers\Filament;

use App\Models\Setting;
use App\Models\WhatnotChannel;
use App\Support\ChannelContext;
use App\Filament\Plugins\ScopedQuickCreatePlugin;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use App\Support\AdminModules;
use App\Http\Middleware\EnforceNavVisibility;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use App\Filament\Pages\DashboardImproved;
use App\Filament\Pages\Auth\Login;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\FontProviders\GoogleFontProvider;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        // Read branding from settings (cached 1hr), fall back to defaults on fresh install
        try {
            $brandName    = Setting::get('brand_name',    'VortexOps');
            $primaryColor = Setting::get('primary_color', '#7c3aed');
            $logoPath     = Setting::get('logo_path');
        } catch (\Exception) {
            $brandName    = 'VortexOps';
            $primaryColor = '#7c3aed';
            $logoPath     = null;
        }

        if (! preg_match('/^#[0-9a-fA-F]{3,8}$/', $primaryColor)) {
            $primaryColor = '#7c3aed';
        }

        // Both resolved as Closures (not plain strings) so they're evaluated at
        // render time rather than here at panel-registration time — registration
        // runs before the session middleware boots, so ChannelContext (session-
        // backed) would always read as unscoped if resolved eagerly here.
        $panel = $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->passwordReset()
            ->profile(\App\Filament\Auth\EditProfile::class, isSimple: false)
            ->userMenuItems([
                'profile' => \Filament\Actions\Action::make('profile')
                    ->label('Profile')->icon('heroicon-o-user-circle')
                    ->url(fn () => filament()->getProfileUrl())
                    ->visible(fn (): bool => ! (auth()->user()?->isStreamerAssistant() ?? false)),
                \Filament\Actions\Action::make('help_guides')
                    ->visible(fn (): bool => ! (auth()->user()?->isStreamerAssistant() ?? false))
                    ->label('Help & Guides')
                    ->icon('heroicon-o-question-mark-circle')
                    ->url(fn (): string => \App\Filament\Pages\HelpCenter::getUrl(panel: 'admin')),
                \Filament\Actions\Action::make('my_notifications')
                    ->visible(fn (): bool => ! (auth()->user()?->isStreamerAssistant() ?? false))
                    ->label('My notifications')
                    ->icon('heroicon-o-bell')
                    ->url(fn (): string => \App\Filament\Pages\MyNotifications::getUrl(panel: 'admin')),
                \Filament\Actions\Action::make('my_pokedex')
                    ->visible(fn (): bool => ! (auth()->user()?->isStreamerAssistant() ?? false))
                    ->label('My Pokédex')
                    ->icon('heroicon-o-sparkles')
                    ->url(fn (): string => \App\Filament\Pages\MyPokedex::getUrl(panel: 'admin')),
            ])
            ->brandName(fn (): string => static::resolveBrandName(ChannelContext::current(), $brandName, $logoPath))
            // The built-in mark has white lettering (made for the old navy bar):
            // on the light bar use the dark-lettered wordmark, white in dark mode.
            ->brandLogo(fn (): ?string => static::themedBuiltInLogo(static::resolveBrandLogo(ChannelContext::current(), $logoPath), 'light'))
            ->darkModeBrandLogo(fn (): ?string => static::themedBuiltInLogo(static::resolveBrandLogo(ChannelContext::current(), $logoPath), 'dark'))
            ->brandLogoHeight('2.75rem')
            ->font('Geist', provider: GoogleFontProvider::class)
            ->viteTheme('resources/css/filament/admin/theme.css')
            // Light for everyone who hasn't picked a theme; a saved choice (the
            // theme switcher stores it in localStorage) is still respected.
            ->defaultThemeMode(\Filament\Enums\ThemeMode::Light)
            // Desktop uses the custom top navigation. Keep Filament's native
            // sidebar behavior for mobile only; do not render a desktop toggle.
            // Mobile-optimized: 6xl on desktop, full width on mobile
            ->maxContentWidth(\Filament\Support\Enums\Width::Full)
            ->globalSearch()
            ->colors([
                'primary' => Color::hex($primaryColor),
                'gray'    => Color::Zinc,
                'info'    => Color::Sky,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'danger'  => Color::Rose,
            ]);

        $isAuthenticatedAdminView = fn (): bool => auth()->check();
        $hasViteManifest = fn (): bool => file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot'));

        $pwaIconsExist = fn (): bool => file_exists(public_path('icons/icon-192.png'));

        return $panel
            ->spa(hasPrefetching: true)
            // The custom top menu and its mobile sheet replace the sidebar on every
            // signed-in page, so don't spend a fifth of each request building it.
            ->sidebarLivewireComponent(\App\Livewire\HiddenSidebar::class)
            // Initials avatars drawn in place rather than fetched from ui-avatars.com on every page.
            ->defaultAvatarProvider(\App\Filament\AvatarProviders\InitialsAvatarProvider::class)
            ->databaseNotifications(fn (): bool => ! (auth()->user()?->isStreamerAssistant() ?? false))
            // 300s meant a streamer could sit for five minutes after an admin
            // requested changes before the bell showed anything, which read as
            // "no notification was sent" when one had been written instantly.
            ->databaseNotificationsPolling('60s')
            ->navigationGroups(array_map(
                // Collapse every group except the primary "Streams" workflow, so the
                // sidebar stays compact — you expand the group you need.
                fn (string $group): NavigationGroup => $group === 'Streams'
                    ? NavigationGroup::make($group)
                    : NavigationGroup::make($group)->collapsed(),
                AdminModules::visibleNavigationGroups(),
            ))
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => <<<'HTML'
                <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
                HTML,
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => $hasViteManifest() && $isAuthenticatedAdminView()
                    ? Blade::render("@vite(['resources/js/app.js'])")
                    : '',
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => ! $isAuthenticatedAdminView()
                    ? ''
                    : '<meta name="vortex-brand-logo" content="' . htmlspecialchars(static::resolveBrandLogo(ChannelContext::current(), $logoPath) ?? '', ENT_QUOTES) . '">',
            )
            // Colosseum warm-up: what the first page after login quietly downloads so
            // the leaderboard arena is already on the device (resources/js/app.js).
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => $isAuthenticatedAdminView() && \App\Livewire\StreamerLeaderboard::canView()
                    ? '<meta name="vortex-arena-warm" content="'.e(json_encode(\App\Support\ColosseumAssets::warm())).'">'
                    : '',
            )
            // Desktop mega navigation is rendered as presentation only, rather than
            // replacing Filament's navigation builder. This keeps route discovery,
            // permissions, and mobile navigation on Filament's stable native path.
            ->renderHook(
                PanelsRenderHook::PAGE_START,
                // Not on the dashboard: it is home, so Back has nowhere to go.
                fn () => ! $isAuthenticatedAdminView() || request()->routeIs('filament.admin.pages.dashboard*')
                    ? ''
                    : view('filament.components.page-back'),
            )
            ->renderHook(
                PanelsRenderHook::PAGE_START,
                fn (array $scopes = []) => ! $isAuthenticatedAdminView()
                    ? ''
                    : view('filament.components.inventory-page-navigation', ['scopes' => $scopes]),
            )

            ->renderHook(
                PanelsRenderHook::TOPBAR_START,
                fn () => ! $isAuthenticatedAdminView()
                    ? ''
                    : view('filament.components.desktop-mega-nav'),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                function () use ($brandName, $primaryColor, $pwaIconsExist): string {
                    $color  = htmlspecialchars($primaryColor, ENT_QUOTES);
                    $bname  = htmlspecialchars($brandName, ENT_QUOTES);
                    $icons  = $pwaIconsExist();
                    $touch  = $icons ? '<link rel="apple-touch-icon" href="'.e(\App\Support\BrandIcons::url('180')).'">' : '';
                    $favicon = $icons ? '<link rel="icon" type="image/png" sizes="32x32" href="'.e(\App\Support\BrandIcons::url('32')).'">' : '';
                    return implode('', [
                        '<link rel="manifest" href="'.e(route('brand.manifest')).'">',
                        "<meta name=\"theme-color\" content=\"{$color}\">",
                        '<meta name="mobile-web-app-capable" content="yes">',
                        '<meta name="apple-mobile-web-app-capable" content="yes">',
                        '<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">',
                        "<meta name=\"apple-mobile-web-app-title\" content=\"{$bname}\">",
                        '<meta name="vortex-app-version" content="'.htmlspecialchars(\App\Support\AppVersion::current(), ENT_QUOTES).'">',
                        $touch,
                        $favicon,
                    ]);
                },
            )
            // Account card pinned to the bottom of the sidebar. Filament renders
            // no sidebar footer in this panel (.fi-sidebar-footer was absent from
            // the DOM), so the design's user block is supplied through this hook.
            ->renderHook(
                PanelsRenderHook::SIDEBAR_FOOTER,
                fn (): string => ! $isAuthenticatedAdminView()
                    ? ''
                    : Blade::render('@include(\'filament.components.sidebar-account\')'),
            )
            // Feedback as a navigation item rather than a button floating over
            // every page. SIDEBAR_NAV_END so it sits under the real links
            // instead of competing with them for the top of the list.
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_END,
                fn (): string => ! $isAuthenticatedAdminView()
                    ? ''
                    : Blade::render('@include(\'filament.components.sidebar-feedback\')'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => ! $isAuthenticatedAdminView() ? '' : view('filament.components.mobile-tabbar'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => ! config('chatify-preview.available', false) || ! $isAuthenticatedAdminView() ? '' : view('filament.components.global-communications-widget'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => auth()->check() && \App\Support\InventoryPopupPolicy::enabledFor(auth()->user())
                    ? Blade::render("@livewire('inventory-price-acknowledgment')")
                    : '',
            )
            ->renderHook(
                // "How this page works", beside every page's title that has help
                // written for it (App\Support\HelpContent). The words load on the
                // first click, from route('help.topics').
                PanelsRenderHook::PAGE_HEADER_HEADING_AFTER,
                fn (array $scopes = []) => ($topic = \App\Support\HelpTopics::forPage($scopes))
                    ? new \Illuminate\Support\HtmlString('<span class="vx-page-help" data-vx-help-url="' . e(route('help.topics')) . '">' . view('components.vx-help', ['topic' => $topic, 'page' => true])->render() . '</span>')
                    : '',
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn () => view('filament.components.login-assets'),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => $isAuthenticatedAdminView()
                    ? '<link rel="stylesheet" href="' . e(asset('css/workspace-consistency.css')) . '?v=' . filemtime(public_path('css/workspace-consistency.css')) . '">'
                    : '',
            )
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn () => view('filament.components.workspace-entry'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                // Off by default: routing every in-page link through SPA navigation made
                // inventory pages hang on phones. VORTEX_SPA_LINKS=true turns it back on.
                fn () => filter_var(env('VORTEX_SPA_LINKS', false), FILTER_VALIDATE_BOOL) ? view('filament.components.spa-links') : '',
            )
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE,
                fn () => view('filament.components.login-pokemon'),
            )
            ->renderHook(
                // The sign-in page's background: a slow wall of Vortex-graded slabs.
                PanelsRenderHook::SIMPLE_LAYOUT_START,
                fn () => view('filament.components.login-wall'),
                scopes: Login::class,
            )
            ->renderHook(
                // A finished report lands on the next page with a little foil confetti (resources/js/delight.js).
                PanelsRenderHook::BODY_END,
                fn () => ($kind = session()->pull('vx_celebrate')) ? new \Illuminate\Support\HtmlString('<div data-vx-celebrate="' . e(is_string($kind) ? $kind : '') . '" hidden></div>') : '',
            )
            ->renderHook(
                // Daily check-in: the first page someone opens each day catches them a Pokémon, shown right away.
                PanelsRenderHook::BODY_END,
                fn () => auth()->check() && ! session()->has('vx_caught') && ($daily = \App\Support\PokemonHooks::checkIn(auth()->user()))
                    ? new \Illuminate\Support\HtmlString(\App\Support\PokemonHooks::revealHtml($daily, 'Daily check-in — welcome back!'))
                    : '',
            )
            ->renderHook(
                // The Pokémon the little action moments can pick from (resources/js/poke-moments.js).
                PanelsRenderHook::BODY_END,
                fn () => new \Illuminate\Support\HtmlString('<script type="application/json" id="vx-dex-pool">' . json_encode(array_keys(\App\Support\Pokedex::DEX)) . '</script>'),
            )
            ->renderHook(
                // Celebrations (resources/js/celebrations.js): the person's level, the running catch event, and a milestone flashed for this page.
                PanelsRenderHook::BODY_END,
                fn () => auth()->check()
                    ? new \Illuminate\Support\HtmlString('<script type="application/json" id="vx-fx">' . json_encode(\App\Support\Celebrations::payload(auth()->user()) + array_filter(['flash' => session()->pull('vx_fx')]), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . '</script>')
                    : '',
            )
            ->renderHook(
                // A report approved on submit caught a Pokémon: delight.js reveals it after the "Report submitted" ball.
                PanelsRenderHook::BODY_END,
                fn () => is_array($c = session()->pull('vx_caught')) && \App\Support\Pokedex::exists($c['species'] ?? null)
                    ? new \Illuminate\Support\HtmlString('<div data-vx-caught="' . e($c['species']) . '" data-shiny="' . (! empty($c['shiny']) ? '1' : '0') . '" data-rarity="' . e($c['rarity'] ?? 'common') . '" data-name="' . e(\App\Support\Pokedex::name($c['species'])) . '" data-event="' . e(($ev = \App\Support\Season::eventOf($c['species'])) ? \App\Support\Season::EVENTS[$ev]['emoji'] . ' ' . \App\Support\Season::EVENTS[$ev]['label'] : '') . '" data-note="' . e($c['note'] ?? '') . '" hidden></div>')
                    : '',
            )
            ->renderHook(
                // Seasonal visitors (October: Gengar), see App\Support\Season.
                PanelsRenderHook::BODY_END,
                fn () => auth()->check() ? view('filament.components.season') : '',
            )
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn () => \App\Support\Impersonation::active() && auth()->check() ? view('filament.components.impersonation-banner') : '',
            )
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn () => app(\App\Services\TeamCommunications::class)->canViewBanners(auth()->user())
                    ? Blade::render("@livewire('announcement-preview')") : '',
            )
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn () => ! auth()->check() || auth()->user()->isStreamerAssistant() ? '' : view('filament.components.clock-banner'),
            )
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn () => (auth()->user()?->canSwitchChannels() ?? false) ? view('filament.components.business-banner') : '',
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                fn (): string => (auth()->user()?->canSwitchChannels() ?? false)
                    ? Blade::render("@livewire('channel-switcher')")
                    : '',
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => ! $isAuthenticatedAdminView()
                    ? ''
                    : view('components.toast-container'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => ! $isAuthenticatedAdminView()
                    ? ''
                    : Blade::render(<<<'HTML'
                    <script>
                    document.addEventListener('DOMContentLoaded', () => {
                        // Show keyboard shortcuts hint in console
                        const shortcuts = 'Press ? to see keyboard shortcuts';
                        console.info('%c' + shortcuts, 'color: #7c3aed; font-size: 12px; font-weight: bold;');
                    });
                    </script>
                    HTML),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => ! $isAuthenticatedAdminView()
                    ? ''
                    : view('filament.components.camera-barcode-scanner'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => ! $isAuthenticatedAdminView()
                    ? ''
                    : view('filament.components.camera-photo-capture'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => <<<'HTML'
                <script>
                // Mobile sidebar touch/swipe gesture handler
                // Note: Filament v5 uses Alpine.js for sidebar state ($store.sidebar.isOpen)
                // The toggle buttons already have x-on:click handlers, so we just add swipe support
                function initMobileSidebarGestures() {
                    const sidebar = document.querySelector('.fi-sidebar');
                    if (!sidebar) return;

                    let touchStartX = 0;
                    let touchEndX = 0;

                    // Swipe gesture support
                    document.addEventListener('touchstart', (e) => {
                        touchStartX = e.changedTouches[0].screenX;
                    }, false);

                    document.addEventListener('touchend', (e) => {
                        touchEndX = e.changedTouches[0].screenX;
                        const swipeThreshold = 50;
                        const diff = touchStartX - touchEndX;

                        // Check if Alpine store is available
                        if (!window.Alpine) return;

                        // Swipe right to open sidebar (from left edge)
                        if (touchStartX < 50 && diff < -swipeThreshold) {
                            const btn = document.querySelector('.fi-topbar-open-sidebar-btn');
                            if (btn) btn.click();
                        }
                        // Swipe left to close sidebar
                        else if (diff > swipeThreshold) {
                            const btn = document.querySelector('.fi-topbar-close-sidebar-btn');
                            if (btn) btn.click();
                        }
                    }, false);

                    // Close sidebar when clicking on a nav link (better UX on mobile)
                    const navItems = sidebar.querySelectorAll('a[href]');
                    navItems.forEach(item => {
                        item.addEventListener('click', () => {
                            const closeBtn = document.querySelector('.fi-topbar-close-sidebar-btn');
                            if (closeBtn && closeBtn.offsetParent !== null) { // Only if visible
                                setTimeout(() => closeBtn.click(), 100);
                            }
                        });
                    });
                }

                // Initialize once Alpine is ready
                document.addEventListener('alpine:init', initMobileSidebarGestures);
                document.addEventListener('DOMContentLoaded', () => {
                    setTimeout(initMobileSidebarGestures, 100);
                });

                // Filament SPA navigation replaces page content without needing
                // a listener after every Livewire morph. Re-bind only after a
                // completed page navigation so routine component updates stay cheap.
                document.addEventListener('livewire:navigated', () => {
                    setTimeout(initMobileSidebarGestures, 100);
                });
                </script>
                HTML,
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => file_exists(public_path('sw.js')) ? <<<'HTML'
                    <script>
                    if (!window.vxPwaConnectionBound) {
                        window.vxPwaConnectionBound = true;
                        let lastBadgeCheck = 0, badgeBusy = false;
                        const syncBadge = async (force = false) => {
                            if (!('setAppBadge' in navigator) || document.hidden || !navigator.onLine || badgeBusy) return;
                            // The Filament bell already obtains this count from the server.
                            // Reuse it rather than issuing another request on every poll.
                            const bell = document.querySelector('[data-vx-unread-count]');
                            if (bell) {
                                const count = Number(bell.dataset.vxUnreadCount);
                                if (Number.isSafeInteger(count) && count >= 0) {
                                    try {
                                        if (count > 0) await navigator.setAppBadge(count);
                                        else await navigator.clearAppBadge?.();
                                    } catch (_) {}
                                    return;
                                }
                            }
                            if (!force && Date.now() - lastBadgeCheck < 60000) return;
                            if (Date.now() - lastBadgeCheck < 3000) return;
                            lastBadgeCheck = Date.now();
                            badgeBusy = true;
                            try {
                                const response = await fetch('/admin/pwa/unread-count', {
                                    credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}
                                });
                                if ([401,403,419].includes(response.status) || response.redirected) {
                                    await navigator.clearAppBadge?.();
                                    return;
                                }
                                if (!response.ok) return;
                                const data = await response.json();
                                if (!Number.isSafeInteger(data.count) || data.count < 0) return;
                                if (data.count > 0) await navigator.setAppBadge(data.count);
                                else await navigator.clearAppBadge?.();
                            } catch (_) {} finally { badgeBusy = false; }
                        };
                        let restoredTimer;
                        const connection = (restored = false) => {
                            clearTimeout(restoredTimer);
                            let notice = document.getElementById('vx-pwa-connection');
                            if (navigator.onLine && !restored) { notice?.remove(); return; }
                            if (!notice) {
                                notice = document.createElement('div');
                                notice.id = 'vx-pwa-connection';
                                notice.setAttribute('role', 'status');
                                notice.style.cssText = 'position:fixed;top:calc(12px + env(safe-area-inset-top,0px));left:12px;right:12px;max-width:440px;margin:auto;padding:12px 16px;border-radius:10px;background:#172033;color:white;text-align:center;z-index:2147483000;box-shadow:0 4px 18px #0003;pointer-events:none;font-size:14px';
                                document.body.append(notice);
                            }
                            notice.textContent = navigator.onLine ? 'Connection restored. Review any interrupted action before retrying.' : 'You are offline. Keep this page open; changes may not save until you reconnect.';
                            if (navigator.onLine) restoredTimer = setTimeout(() => notice.remove(), 6000);
                        };
                        window.addEventListener('offline', () => connection());
                        window.addEventListener('online', () => { connection(true); syncBadge(true); });
                        document.addEventListener('visibilitychange', () => { if (!document.hidden) { connection(); syncBadge(); } });
                        document.addEventListener('livewire:navigated', () => { connection(); syncBadge(); });
                        // Read state is reconciled with the server, not incremented
                        // optimistically. Hidden tabs do not poll.
                        setInterval(syncBadge, 60000);
                        connection();
                        syncBadge(true);
                    }
                    if ('serviceWorker' in navigator && !window.vxPwaUpdatesBound) {
                        window.vxPwaUpdatesBound = true;
                        let registration, lastCheck = 0;
                        let hadController = !!navigator.serviceWorker.controller;
                        navigator.serviceWorker.addEventListener('controllerchange', () => {
                            if (!hadController) { hadController = true; return; }
                            if (document.getElementById('vx-pwa-update')) return;
                            const notice = document.createElement('div');
                            notice.id = 'vx-pwa-update';
                            notice.setAttribute('role', 'status');
                            notice.style.cssText = 'position:fixed;bottom:calc(80px + env(safe-area-inset-bottom,0px));left:12px;right:12px;max-width:420px;margin:auto;z-index:2147483000;background:#172033;color:white;padding:14px;border-radius:12px;box-shadow:0 8px 30px #0004;display:flex;gap:12px;align-items:center';
                            const message = document.createElement('span');
                            message.textContent = 'VortexOps update available. Finish your current work, then refresh.';
                            const refresh = document.createElement('button');
                            refresh.type = 'button';
                            refresh.textContent = 'Refresh';
                            refresh.style.cssText = 'background:white;color:#172033;padding:10px;border-radius:8px;font-weight:600';
                            refresh.onclick = () => window.location.reload();
                            notice.append(message, refresh);
                            document.body.append(notice);
                        });
                        const check = async () => {
                            if (!navigator.onLine || document.hidden || Date.now() - lastCheck < 60000) return;
                            lastCheck = Date.now();
                            try {
                                registration ??= await navigator.serviceWorker.register('/sw.js', {scope:'/',updateViaCache:'none'});
                                await registration.update();
                            } catch (_) { /* Retry on next foreground check. */ }
                        };
                        if (document.readyState === 'complete') check();
                        else window.addEventListener('load', check, {once:true});
                        document.addEventListener('visibilitychange', check);
                        window.addEventListener('online', check);
                        setInterval(check, 300000);
                    }
                    </script>
                    HTML : '',
            )
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->renderHook(PanelsRenderHook::BODY_END, fn () => auth()->check() ? view('filament.components.guided-help') : '')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                \App\Filament\Pages\OwnerMessageAudit::class,
                DashboardImproved::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                // Shared inline scripts/styles become cached files (see the class).
                \App\Http\Middleware\ExternalizeInlineAssets::class,
            ])
            ->middleware([\App\Http\Middleware\RequirePasswordChange::class], isPersistent: true)
            ->plugins([
                FilamentShieldPlugin::make(),
                ScopedQuickCreatePlugin::make()
                    ->excludes([
                        \App\Filament\Resources\PayoutResource::class,
                        \App\Filament\Resources\WeeklyPayoutBatchResource::class,
                        \App\Filament\Resources\ActivityLogResource::class,
                        // Quick Create inserts with whatever the form supplies.
                        // These records cannot exist without a parent show, so
                        // an empty create hits a NOT NULL show_id and 500s.
                        // They are created from the show they belong to.
                        \App\Filament\Resources\ShipmentResource::class,
                        \App\Filament\Resources\ShippingSurchargeResource::class,
                        \App\Filament\Resources\DeductionRequestResource::class,
                        \App\Filament\Resources\StreamerLogResource::class,
                    ])
                    ->hidden(fn () => ! (auth()->user()?->isAdmin() || auth()->user()?->isOwner() || auth()->user()?->isStreamer())),
            ])
            ->authMiddleware([
                Authenticate::class,
                // After Authenticate, so there is a user to read roles from.
                // Central enforcement of the per-role page visibility set on
                // Roles & Permissions — see the middleware for why it does not
                // live in each class's canAccess().
                EnforceNavVisibility::class,
            ]);
    }

    /**
     * Precedence: the active channel's own title, else the global brand name —
     * except when falling back to the built-in SVG logo (no channel logo, no
     * global logo), which already contains the wordmark so the text is hidden.
     */
    public static function resolveBrandName(?WhatnotChannel $channel, string $brandName, ?string $logoPath): string
    {
        if ($channel?->display_title) {
            return $channel->display_title;
        }

        if (! $channel?->logo_path && ! $logoPath && file_exists(public_path('images/vb-logo-sidebar.svg'))) {
            return '';
        }

        return $brandName;
    }

    /** The built-in logo swapped for its light- or dark-bar wordmark; any uploaded logo unchanged. */
    public static function themedBuiltInLogo(?string $logo, string $mode): ?string
    {
        $file = 'images/vx-nav-logo-'.($mode === 'dark' ? 'dark' : 'light').'.svg';
        if ($logo !== null && str_ends_with($logo, 'images/vb-logo-sidebar.svg') && file_exists(public_path($file))) {
            return asset($file);
        }

        return $logo;
    }

    /** Precedence: the active channel's own logo, else the global logo, else the built-in SVG. */
    public static function resolveBrandLogo(?WhatnotChannel $channel, ?string $logoPath): ?string
    {
        if ($channel?->logo_path && file_exists(storage_path('app/public/' . $channel->logo_path))) {
            return asset('storage/' . $channel->logo_path);
        }

        if ($logoPath && file_exists(storage_path('app/public/' . $logoPath))) {
            return asset('storage/' . $logoPath);
        }

        if (file_exists(public_path('images/vb-logo-sidebar.svg'))) {
            return asset('images/vb-logo-sidebar.svg');
        }

        return null;
    }
}
