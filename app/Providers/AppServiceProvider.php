<?php

namespace App\Providers;

use App\Services\RuntimeSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ponytail: replace trust store only. Certificate verification stays on.
        $caBundle = (string) env('CURL_CA_BUNDLE', '');
        $caPath = $caBundle === '' ? '' : (str_starts_with($caBundle, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $caBundle) ? $caBundle : base_path($caBundle));
        if ($caPath !== '' && is_file($caPath)) {
            Http::globalOptions(['verify' => $caPath]);
        }

        if (! $this->app->runningUnitTests()) {
            $this->app->make(RuntimeSettings::class)->applyToConfig();
        }
    }
}
