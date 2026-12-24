<?php

use App\Http\Controllers\Admin\ApiController;
use App\Http\Controllers\Admin\BuilderController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\CdnController;
use App\Http\Controllers\Admin\CommentController;
use App\Http\Controllers\Admin\ContactController;
use App\Http\Controllers\Admin\CouponController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\MediaController;
use App\Http\Controllers\Admin\MenuController;
use App\Http\Controllers\Admin\ModuleController;
use App\Http\Controllers\Admin\McpController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\PageController;
use App\Http\Controllers\Admin\PaymentGatewayController;
use App\Http\Controllers\Admin\PluginController;
use App\Http\Controllers\Admin\PluginMarketplaceController;
use App\Http\Controllers\Admin\PostController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\SeoController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SiteAddressController;
use App\Http\Controllers\Admin\SubscriberController;
use App\Http\Controllers\Admin\SystemController;
use App\Http\Controllers\Admin\ThemeController;
use App\Http\Controllers\Admin\ThemeMarketplaceController;
use App\Http\Controllers\Admin\ToolsController;
use App\Http\Controllers\Admin\TransferController;
use App\Http\Controllers\Admin\UpdateController;
use App\Http\Controllers\Admin\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin panel
|--------------------------------------------------------------------------
| The prefix comes from CMS_ADMIN_PREFIX in .env, so a site owner can move the
| panel off the predictable /admin path without touching code.
|
| Module-owned sections are wrapped in 'module:<slug>' as well as being hidden
| from the navigation, so a disabled module cannot be reached by typing a URL.
*/

Route::prefix(config('cms.admin_prefix', 'admin'))
    ->name('admin.')
    ->middleware('installed')
    ->group(function () {

        Route::middleware('guest')->group(function () {
            Route::get('login', [LoginController::class, 'show'])->name('login');
            Route::post('login', [LoginController::class, 'attempt'])
                ->middleware('throttle:10,1')
                ->name('login.attempt');
        });

        Route::post('logout', [LoginController::class, 'logout'])->name('logout');

        Route::middleware(['auth', 'staff', '2fa'])->group(function () {

            Route::get('/', DashboardController::class)->name('dashboard');

            // Content ---------------------------------------------------
            Route::middleware('module:pages')->group(function () {
                Route::resource('pages', PageController::class);
            });

            Route::middleware('module:blog')->group(function () {
                Route::resource('posts', PostController::class);
                Route::delete('comments', [CommentController::class, 'bulkDestroy'])->name('comments.bulk-destroy');
                Route::patch('comments/{comment}/body', [CommentController::class, 'updateBody'])
                    ->middleware('staff:admin')->name('comments.update-body');
                Route::resource('comments', CommentController::class)->only(['index', 'update', 'destroy']);
                Route::patch('comments/{comment}/approve', [CommentController::class, 'approve'])->name('comments.approve');
            });

            // Categories serve both the blog and the shop, so the section
            // stays available while either of them is on.
            Route::resource('categories', CategoryController::class);

            Route::resource('menus', MenuController::class);
            Route::post('menus/{menu}/items', [MenuController::class, 'storeItem'])->name('menus.items.store');
            Route::patch('menu-items/{item}', [MenuController::class, 'updateItem'])->name('menus.items.update');
            Route::delete('menu-items/{item}', [MenuController::class, 'destroyItem'])->name('menus.items.destroy');
            Route::post('menus/{menu}/reorder', [MenuController::class, 'reorder'])->name('menus.reorder');

            // Shop ------------------------------------------------------
            Route::middleware('module:shop')->group(function () {
                Route::resource('products', ProductController::class);
                Route::resource('coupons', CouponController::class);

                Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
                Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
                Route::patch('orders/{order}/status', [OrderController::class, 'updateStatus'])->name('orders.status');
                Route::patch('orders/{order}/payment', [OrderController::class, 'markPaid'])->name('orders.paid');
                Route::post('orders/{order}/refund', [OrderController::class, 'refund'])->name('orders.refund');
                Route::post('orders/{order}/reconcile', [OrderController::class, 'reconcile'])->name('orders.reconcile');
                Route::get('orders/{order}/invoice', [OrderController::class, 'invoice'])->name('orders.invoice');
            });

            // Gateway credentials are secrets, so this section is admin-only
            // even though the shop itself is not.
            Route::middleware(['module:payments', 'staff:admin'])->group(function () {
                Route::get('payments', [PaymentGatewayController::class, 'index'])->name('payments.index');
                Route::get('payments/{gateway}', [PaymentGatewayController::class, 'edit'])->name('payments.edit');
                Route::put('payments/{gateway}', [PaymentGatewayController::class, 'update'])->name('payments.update');
                Route::patch('payments/{gateway}/toggle', [PaymentGatewayController::class, 'toggle'])->name('payments.toggle');
            });

            // Media -----------------------------------------------------
            Route::get('media', [MediaController::class, 'index'])->name('media.index');
            Route::post('media', [MediaController::class, 'store'])->name('media.store');
            Route::patch('media/{medium}', [MediaController::class, 'update'])->name('media.update');
            Route::delete('media/{medium}', [MediaController::class, 'destroy'])->name('media.destroy');
            Route::get('media/browse', [MediaController::class, 'browse'])->name('media.browse');

            // Media storage --------------------------------------------
            // Bucket keys are credentials, and pressing the wrong button here
            // moves every file on the site, so this is an owner's screen.
            Route::middleware(['module:cdn', 'staff:admin'])->prefix('cdn')->name('cdn.')->group(function () {
                Route::get('/', [CdnController::class, 'index'])->name('index');

                // The batch actions are declared before {provider} so neither
                // "push" nor "pull" can be read as a provider slug.
                Route::post('push', [CdnController::class, 'push'])->name('push');
                Route::post('pull', [CdnController::class, 'pull'])->name('pull');

                Route::get('{provider}', [CdnController::class, 'edit'])->name('edit');
                Route::put('{provider}', [CdnController::class, 'update'])->name('update');
                Route::post('{provider}/test', [CdnController::class, 'test'])
                    ->middleware('throttle:20,1')
                    ->name('test');
                Route::post('{provider}/enable', [CdnController::class, 'enable'])->name('enable');
                Route::post('{provider}/disable', [CdnController::class, 'disable'])->name('disable');
            });

            // Users -----------------------------------------------------
            // Admin-only without exception: anything that can create an
            // account, change a password or clear someone's second factor is
            // a way to become another user, so an editor must not reach it.
            Route::middleware('staff:admin')->group(function () {
                Route::resource('users', UserController::class);
                Route::patch('users/{user}/status', [UserController::class, 'toggleStatus'])->name('users.status');
                Route::delete('users/{user}/two-factor', [UserController::class, 'resetTwoFactor'])->name('users.two-factor.reset');
            });

            // Marketing -------------------------------------------------
            Route::middleware('module:contact')->group(function () {
                Route::get('contact-submissions', [ContactController::class, 'index'])->name('contact.index');
                Route::delete('contact-submissions', [ContactController::class, 'bulkDestroy'])->name('contact.bulk-destroy');
                Route::get('contact-submissions/{submission}', [ContactController::class, 'show'])->name('contact.show');
                Route::delete('contact-submissions/{submission}', [ContactController::class, 'destroy'])->name('contact.destroy');
            });

            Route::middleware('module:newsletter')->group(function () {
                Route::get('subscribers', [SubscriberController::class, 'index'])->name('subscribers.index');
                Route::get('subscribers/export', [SubscriberController::class, 'export'])->name('subscribers.export');
                Route::delete('subscribers/{subscriber}', [SubscriberController::class, 'destroy'])->name('subscribers.destroy');
            });

            // SEO -------------------------------------------------------
            Route::middleware('module:seo')->group(function () {
                Route::get('seo', [SeoController::class, 'index'])->name('seo.index');
                Route::put('seo/meta/{routeKey}', [SeoController::class, 'updateMeta'])->name('seo.meta.update');
                Route::get('seo/redirects', [SeoController::class, 'redirects'])->name('seo.redirects');
                Route::post('seo/redirects', [SeoController::class, 'storeRedirect'])->name('seo.redirects.store');
                Route::delete('seo/redirects/{redirect}', [SeoController::class, 'destroyRedirect'])->name('seo.redirects.destroy');
                Route::post('seo/sitemap/ping', [SeoController::class, 'pingSitemap'])->name('seo.sitemap.ping');
            });

            // Appearance ------------------------------------------------
            // A theme is Blade, and Blade is compiled to PHP and executed, so
            // installing or activating one is equivalent to deploying code.
            // That is an owner's decision, never an editor's.
            Route::middleware('staff:admin')->group(function () {
                // The theme directory. Declared before the {slug} routes below
                // so "marketplace" can never be read as a theme's folder name.
                Route::get('themes/marketplace', [ThemeMarketplaceController::class, 'index'])->name('themes.marketplace.index');
                Route::post('themes/marketplace/refresh', [ThemeMarketplaceController::class, 'refresh'])->name('themes.marketplace.refresh');
                Route::get('themes/marketplace/{slug}', [ThemeMarketplaceController::class, 'show'])->name('themes.marketplace.show');
                Route::post('themes/marketplace/{slug}/install', [ThemeMarketplaceController::class, 'install'])
                    ->middleware('throttle:10,1')
                    ->name('themes.marketplace.install');

                Route::get('themes', [ThemeController::class, 'index'])->name('themes.index');
                Route::post('themes/upload', [ThemeController::class, 'upload'])->name('themes.upload');
                Route::post('themes/{slug}/activate', [ThemeController::class, 'activate'])->name('themes.activate');
                Route::delete('themes/{slug}', [ThemeController::class, 'destroy'])->name('themes.destroy');
                Route::post('themes/sync', [ThemeController::class, 'sync'])->name('themes.sync');
            });

            // Visual builder --------------------------------------------
            Route::prefix('builder')->name('builder.')->group(function () {
                Route::get('/', [BuilderController::class, 'index'])->name('index');

                // The editor and the document loaded into its canvas.
                Route::get('edit/{type}/{id}', [BuilderController::class, 'edit'])->name('edit');
                Route::get('preview/{type}/{id}', [BuilderController::class, 'preview'])->name('preview');
                Route::get('region/{region}', [BuilderController::class, 'editRegion'])->name('region');
                Route::get('region/{region}/preview', [BuilderController::class, 'previewRegion'])->name('preview.region');

                // Saved sections. Declared before the {layout} routes so
                // "presets" is never mistaken for a layout id.
                Route::get('presets', [BuilderController::class, 'presets'])->name('presets');
                Route::post('presets', [BuilderController::class, 'storePreset'])->name('presets.store');
                Route::delete('presets/{preset:id}', [BuilderController::class, 'destroyPreset'])->name('presets.destroy');

                Route::patch('toggle/{type}/{id}', [BuilderController::class, 'toggle'])->name('toggle');

                // A ready-made starting point for a theme region.
                Route::get('starter/{region}/{key}', [BuilderController::class, 'starter'])->name('starter');

                // Endpoints the editor talks to while you work.
                Route::post('{layout}/draft', [BuilderController::class, 'saveDraft'])->name('draft');
                Route::post('{layout}/publish', [BuilderController::class, 'publish'])->name('publish');
                Route::post('{layout}/render', [BuilderController::class, 'render'])->name('render');
                Route::post('{layout}/styles', [BuilderController::class, 'styles'])->name('styles');

                // The recovery path: discard a layout and fall back to the
                // theme's own markup, or to the classic editor content.
                Route::post('{layout}/restore-default', [BuilderController::class, 'restoreDefault'])->name('restore-default');

                Route::get('{layout}/revisions', [BuilderController::class, 'revisions'])->name('revisions');
                Route::post('{layout}/revisions/{revision}/restore', [BuilderController::class, 'restore'])->name('revisions.restore');
            });

            // System ----------------------------------------------------
            // Switching a module off removes routes and sections from the
            // whole site, which is a configuration decision, not an editing one.
            Route::middleware('staff:admin')->group(function () {
                Route::get('modules', [ModuleController::class, 'index'])->name('modules.index');
                Route::patch('modules/{slug}/toggle', [ModuleController::class, 'toggle'])->name('modules.toggle');

                // Plugins are code from outside the release. Installing or
                // switching one on is deploying it.
                // The plugin directory. Declared before the {slug} routes so
                // "marketplace" is never read as a plugin's folder name.
                Route::get('plugins/marketplace', [PluginMarketplaceController::class, 'index'])->name('plugins.marketplace.index');
                Route::post('plugins/marketplace/refresh', [PluginMarketplaceController::class, 'refresh'])->name('plugins.marketplace.refresh');
                Route::get('plugins/marketplace/{slug}', [PluginMarketplaceController::class, 'show'])->name('plugins.marketplace.show');
                Route::post('plugins/marketplace/{slug}/install', [PluginMarketplaceController::class, 'install'])
                    ->middleware('throttle:10,1')
                    ->name('plugins.marketplace.install');

                Route::get('plugins', [PluginController::class, 'index'])->name('plugins.index');
                Route::post('plugins/upload', [PluginController::class, 'upload'])
                    ->middleware('throttle:10,1')
                    ->name('plugins.upload');
                Route::patch('plugins/{slug}/toggle', [PluginController::class, 'toggle'])->name('plugins.toggle');
                Route::delete('plugins/{slug}', [PluginController::class, 'destroy'])->name('plugins.destroy');
            });

            Route::middleware(['module:mcp,blog', 'staff:admin'])->prefix('mcp')->name('mcp.')->group(function () {
                Route::get('/', [McpController::class, 'index'])->name('index');
                Route::post('tokens', [McpController::class, 'store'])->name('store');
                Route::delete('tokens/{token}', [McpController::class, 'destroy'])->name('destroy');
            });

            // Mobile API. Registering an app issues a credential that opens
            // the storefront to a program, so this is an owner's screen and
            // never an editor's.
            Route::middleware(['module:api', 'staff:admin'])->prefix('api')->name('api.')->group(function () {
                Route::get('/', [ApiController::class, 'index'])->name('index');
                Route::put('features', [ApiController::class, 'updateFeatures'])->name('features');
                Route::put('security', [ApiController::class, 'updateSecurity'])->name('security');

                Route::post('apps', [ApiController::class, 'storeClient'])->name('apps.store');
                Route::post('apps/{client}/secret', [ApiController::class, 'regenerateSecret'])->name('apps.secret');
                Route::patch('apps/{client}/toggle', [ApiController::class, 'toggleClient'])->name('apps.toggle');
                Route::delete('apps/{client}', [ApiController::class, 'destroyClient'])->name('apps.destroy');

                Route::delete('sessions', [ApiController::class, 'revokeAllTokens'])->name('sessions.revoke-all');
                Route::delete('sessions/{token}', [ApiController::class, 'revokeToken'])->name('sessions.revoke');
            });

            // Settings screens are admin-only; editors stop at content.
            Route::middleware('staff:admin')->group(function () {
                Route::get('settings/{group?}', [SettingsController::class, 'edit'])->name('settings.edit');
                Route::put('settings/{group}', [SettingsController::class, 'update'])->name('settings.update');

                Route::get('system', [SystemController::class, 'index'])->name('system.index');
                Route::get('system/activity', [SystemController::class, 'activity'])->name('system.activity');
                Route::get('system/logs', [SystemController::class, 'logs'])->name('system.logs');
                Route::delete('system/logs', [SystemController::class, 'clearLogs'])->name('system.logs.clear');
                Route::post('system/security-check', [SystemController::class, 'checkExposure'])->name('system.security-check');

                // Moving a copied database to a new domain. Admin-only: it
                // rewrites content across the whole site in one go.
                Route::get('system/site-address', [SiteAddressController::class, 'index'])->name('system.site-address');
                Route::post('system/site-address/preview', [SiteAddressController::class, 'preview'])->name('system.site-address.preview');
                Route::post('system/site-address', [SiteAddressController::class, 'apply'])->name('system.site-address.apply');

                // Updates. Admin-only, and never reachable by an editor: this
                // group rewrites the application's own code.
                Route::get('updates', [UpdateController::class, 'index'])->name('updates.index');
                Route::post('updates/check', [UpdateController::class, 'check'])->name('updates.check');
                Route::post('updates/apply', [UpdateController::class, 'apply'])->name('updates.apply');
                Route::get('updates/finalize', [UpdateController::class, 'finalize'])->name('updates.finalize');
                // Catches up a database left behind by files copied in by hand.
                Route::post('updates/finish', [UpdateController::class, 'finish'])->name('updates.finish');
                Route::post('updates/rollback', [UpdateController::class, 'rollback'])->name('updates.rollback');
                Route::post('updates/backup', [UpdateController::class, 'backupNow'])->name('updates.backup');
                Route::get('updates/backups/{name}', [UpdateController::class, 'downloadBackup'])->name('updates.backups.download');
                Route::delete('updates/backups/{name}', [UpdateController::class, 'destroyBackup'])->name('updates.backups.destroy');

                Route::post('tools/cache/clear', [ToolsController::class, 'clearCache'])->name('tools.cache.clear');
                Route::post('tools/cache/optimize', [ToolsController::class, 'optimize'])->name('tools.cache.optimize');
                Route::post('tools/storage/link', [ToolsController::class, 'storageLink'])->name('tools.storage.link');
                Route::post('tools/mail/test', [ToolsController::class, 'testMail'])->name('tools.mail.test');
                Route::post('tools/sms/test', [ToolsController::class, 'testSms'])->name('tools.sms.test');
                Route::post('tools/push/credentials', [ToolsController::class, 'uploadPushCredentials'])
                    ->middleware(['module:firebase', 'throttle:20,1'])
                    ->name('tools.push.credentials');
                Route::post('tools/push/test', [ToolsController::class, 'testPush'])->name('tools.push.test');
                Route::post('tools/search/rebuild', [ToolsController::class, 'rebuildSearch'])->name('tools.search.rebuild');

                // Import & export. Admin-only for the same reason the updater
                // is: an import writes content, can create accounts, and
                // fetches files from an address somebody else chose.
                Route::middleware('module:transfer')->prefix('import-export')->name('transfer.')->group(function () {
                    Route::get('/', [TransferController::class, 'index'])->name('index');
                    Route::post('export', [TransferController::class, 'export'])->name('export');

                    Route::post('upload', [TransferController::class, 'upload'])
                        ->middleware('throttle:20,1')
                        ->name('upload');

                    // A parked upload: read and described first, applied only
                    // when the person says so.
                    Route::get('review/{token}', [TransferController::class, 'review'])->name('review');
                    Route::post('review/{token}', [TransferController::class, 'run'])->name('run');
                    Route::delete('review/{token}', [TransferController::class, 'discard'])->name('discard');
                });
            });
        });
    });
