<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // The /up health page also checks the database (the website monitor reads it).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Foundation\Events\DiagnosingHealth::class, fn () => \Illuminate\Support\Facades\DB::select('select 1'));

        $this->clearSavedPagesOnChange();

        // SMTP details saved in Admin → System → Site settings override .env.
        // Skipped on a fresh upload with no database yet (the installer runs first).
        if (!\App\Http\Controllers\InstallController::notConfigured()) {
            \App\Support\SystemSettings::applyEnvironment();
            \App\Support\SystemSettings::applyMail();
            \App\Support\SystemSettings::applyUrl();
        }

        Gate::before(function (User $user) {
            try {
                return $user->isSuperAdmin() ? true : null;
            } catch (\Throwable $e) {
                return null;
            }
        });
    }

    /**
     * Saved copies of public pages (PageCache) are thrown away whenever website content changes:
     * any model saved or deleted (admin, billing app, scheduled publishing, review sync), and after
     * any change sent to admin or the content API (some screens write without models).
     * Visitor counters, 404 logs and enquiries change nothing on the pages, so they are skipped.
     */
    private function clearSavedPagesOnChange(): void
    {
        $skip = [
            \App\Models\SiteEvent::class,
            \App\Models\NotFoundLog::class,
            \App\Models\Message::class,
            \App\Models\DeployLog::class,
            \App\Models\IndexStatus::class,
            \Illuminate\Notifications\DatabaseNotification::class,
        ];
        $flush = function (string $event, array $payload) use ($skip) {
            $model = $payload[0] ?? null;
            if ($model && !in_array($model::class, $skip, true)) {
                \App\Http\Middleware\PageCache::flush();
            }
        };
        \Illuminate\Support\Facades\Event::listen('eloquent.saved: *', $flush);
        \Illuminate\Support\Facades\Event::listen('eloquent.deleted: *', $flush);

        $this->app->terminating(function () {
            $request = $this->app->bound('request') ? $this->app['request'] : null;
            if ($request && !$this->app->runningInConsole() && !$request->isMethodSafe() && $request->is('admin', 'admin/*', 'api/*')) {
                \App\Http\Middleware\PageCache::flush();
            }
        });
    }
}
