<?php

namespace Mrezdev\LaravelTalkto;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Mrezdev\LaravelTalkto\Console\Commands\MakeTalktoIncomingCommand;
use Mrezdev\LaravelTalkto\Console\Commands\MakeTalktoIntegrationCommand;
use Mrezdev\LaravelTalkto\Console\Commands\MakeTalktoOutgoingCommand;
use Mrezdev\LaravelTalkto\Console\Commands\RecoverTalktoMessageCommand;
use Mrezdev\LaravelTalkto\Console\Commands\RepairTalktoPayloadHashCommand;
use Mrezdev\LaravelTalkto\Console\Commands\ReportTalktoMessagesCommand;
use Mrezdev\LaravelTalkto\Console\Commands\ReprocessTalktoDeadLettersCommand;
use Mrezdev\LaravelTalkto\Console\Commands\RetryFailedTalktoMessagesCommand;
use Mrezdev\LaravelTalkto\Console\Commands\SecurityAuditTalktoCommand;
use Mrezdev\LaravelTalkto\Console\Commands\TalktoAuditSecurityCommand;
use Mrezdev\LaravelTalkto\Console\Commands\TalktoDispatchIntentsCommand;
use Mrezdev\LaravelTalkto\Console\Commands\TalktoDoctorCommand;
use Mrezdev\LaravelTalkto\Console\Commands\TalktoPruneCommand;
use Mrezdev\LaravelTalkto\Console\Commands\TalktoRecoverStaleCommand;
use Mrezdev\LaravelTalkto\Console\Commands\TalktoRecoverUndispatchedCommand;
use Mrezdev\LaravelTalkto\Console\Commands\TraceTalktoMessageCommand;
use Mrezdev\LaravelTalkto\Contracts\ResultCallbackReceiverContract;
use Mrezdev\LaravelTalkto\Contracts\ResultCallbackSenderContract;
use Mrezdev\LaravelTalkto\Contracts\TalktoHttpClient;
use Mrezdev\LaravelTalkto\Contracts\TalktoIncomingHandlerRegistryContract;
use Mrezdev\LaravelTalkto\Contracts\TalktoOutgoingTargetRegistryContract;
use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Pipelines\ProcessIncomingTalktoMessagePipeline;
use Mrezdev\LaravelTalkto\Pipelines\ReceiveIncomingTalktoMessagePipeline;
use Mrezdev\LaravelTalkto\Pipelines\SendOutgoingTalktoMessagePipeline;
use Mrezdev\LaravelTalkto\Services\LaravelTalktoHttpClient;
use Mrezdev\LaravelTalkto\Services\Panel\TalktoPanelActionExecutor;
use Mrezdev\LaravelTalkto\Services\Panel\TalktoPanelActiveHealthChecker;
use Mrezdev\LaravelTalkto\Services\Panel\TalktoPanelConnectionHealthChecker;
use Mrezdev\LaravelTalkto\Services\Panel\TalktoPanelConnectionRegistry;
use Mrezdev\LaravelTalkto\Services\Panel\TalktoPanelMessageQuery;
use Mrezdev\LaravelTalkto\Services\Scaffolding\TalktoIncomingScaffolder;
use Mrezdev\LaravelTalkto\Services\Scaffolding\TalktoOutgoingScaffolder;
use Mrezdev\LaravelTalkto\Services\Scaffolding\TalktoScaffoldNameResolver;
use Mrezdev\LaravelTalkto\Services\Scaffolding\TalktoScaffoldPathResolver;
use Mrezdev\LaravelTalkto\Services\Scaffolding\TalktoScaffoldWriter;
use Mrezdev\LaravelTalkto\Services\Scaffolding\TalktoStubRenderer;
use Mrezdev\LaravelTalkto\Services\TalktoCallbackStatusInspector;
use Mrezdev\LaravelTalkto\Services\TalktoDeadLetterQueue;
use Mrezdev\LaravelTalkto\Services\TalktoHealthChecker;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingHandlerRegistry;
use Mrezdev\LaravelTalkto\Services\TalktoMetricsCollector;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingTargetRegistry;
use Mrezdev\LaravelTalkto\Services\TalktoPruningService;
use Mrezdev\LaravelTalkto\Services\TalktoRecovery;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackMessageFactory;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackReceiver;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackSender;
use Mrezdev\LaravelTalkto\Services\TalktoRetryPolicy;
use Mrezdev\LaravelTalkto\Services\TalktoSecurityAuditor;
use Mrezdev\LaravelTalkto\Services\TalktoSignedRequestDecoder;
use Mrezdev\LaravelTalkto\Services\TalktoStaleMessageRecoveryService;
use Mrezdev\LaravelTalkto\Support\Panel\TalktoPanelJsonPresenter;
use Mrezdev\LaravelTalkto\Support\TalktoSecurityRedactor;

class LaravelTalktoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/talkto.php', 'talkto');
        $this->app->singleton(TalktoIncomingHandlerRegistry::class);
        $this->app->alias(TalktoIncomingHandlerRegistry::class, TalktoIncomingHandlerRegistryContract::class);
        $this->app->singleton(TalktoOutgoingTargetRegistry::class);
        $this->app->alias(TalktoOutgoingTargetRegistry::class, TalktoOutgoingTargetRegistryContract::class);
        $this->app->bind(TalktoHttpClient::class, LaravelTalktoHttpClient::class);
        $this->app->bind(TalktoRetryPolicy::class);
        $this->app->singleton(TalktoSecurityRedactor::class);
        $this->app->bind(TalktoSecurityAuditor::class);
        $this->app->bind(TalktoPruningService::class);
        $this->app->bind(TalktoRecoveryContract::class, TalktoRecovery::class);
        $this->app->bind(TalktoStaleMessageRecoveryService::class);
        $this->app->bind(TalktoDeadLetterQueue::class);
        $this->app->bind(TalktoMetricsCollector::class);
        $this->app->bind(TalktoHealthChecker::class);
        $this->app->bind(TalktoCallbackStatusInspector::class);
        $this->app->bind(TalktoPanelActionExecutor::class);
        $this->app->bind(TalktoPanelActiveHealthChecker::class);
        $this->app->bind(TalktoPanelMessageQuery::class);
        $this->app->bind(TalktoPanelConnectionRegistry::class);
        $this->app->bind(TalktoPanelConnectionHealthChecker::class);
        $this->app->bind(TalktoPanelJsonPresenter::class);
        $this->app->bind(TalktoResultCallbackMessageFactory::class);
        $this->app->bind(TalktoSignedRequestDecoder::class);
        $this->app->bind(ResultCallbackSenderContract::class, TalktoResultCallbackSender::class);
        $this->app->bind(ResultCallbackReceiverContract::class, TalktoResultCallbackReceiver::class);
        $this->app->bind(ReceiveIncomingTalktoMessagePipeline::class);
        $this->app->bind(ProcessIncomingTalktoMessagePipeline::class);
        $this->app->bind(SendOutgoingTalktoMessagePipeline::class);
        $this->app->bind(TalktoScaffoldNameResolver::class);
        $this->app->bind(TalktoScaffoldPathResolver::class);
        $this->app->bind(TalktoStubRenderer::class);
        $this->app->bind(TalktoScaffoldWriter::class);
        $this->app->bind(TalktoIncomingScaffolder::class);
        $this->app->bind(TalktoOutgoingScaffolder::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'talkto');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'talkto');

        if ($this->app->runningInConsole()) {
            $this->commands([
                MakeTalktoIncomingCommand::class,
                MakeTalktoIntegrationCommand::class,
                MakeTalktoOutgoingCommand::class,
                RepairTalktoPayloadHashCommand::class,
                RetryFailedTalktoMessagesCommand::class,
                RecoverTalktoMessageCommand::class,
                ReprocessTalktoDeadLettersCommand::class,
                ReportTalktoMessagesCommand::class,
                TraceTalktoMessageCommand::class,
                SecurityAuditTalktoCommand::class,
                TalktoAuditSecurityCommand::class,
                TalktoDoctorCommand::class,
                TalktoPruneCommand::class,
                TalktoRecoverStaleCommand::class,
                TalktoRecoverUndispatchedCommand::class,
                TalktoDispatchIntentsCommand::class,
            ]);
        }

        $this->publishes([
            __DIR__.'/../config/talkto.php' => config_path('talkto.php'),
        ], 'laravel-talkto-config');
        $this->publishes([
            __DIR__.'/../config/talkto.php' => config_path('talkto.php'),
        ], 'talkto-config');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], [
            'laravel-talkto-migrations',
            'talkto-migrations',
        ]);

        $this->publishesMigrations([
            __DIR__.'/../database/dispatch-intents' => database_path('migrations'),
        ], 'talkto-dispatch-intent-migrations');

        $this->publishes([
            __DIR__.'/../resources/views/panel' => resource_path('views/vendor/talkto/panel'),
        ], 'talkto-panel-views');

        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/talkto'),
        ], 'laravel-talkto-translations');
        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/talkto'),
        ], 'talkto-translations');

        if (config('talkto.migrations.enabled', false)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if (config('talkto.dispatch_intents.migrations_enabled', false)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/dispatch-intents');
        }

        if (config('talkto.routes.enabled', false)) {
            $this->registerRouteRateLimiter();
            $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        }

        if (config('talkto.panel.enabled', false) === true) {
            $this->loadPanelRoutes();
        }
    }

    private function loadPanelRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $prefix = config('talkto.panel.route.prefix', 'talkto');
        $domain = config('talkto.panel.route.domain');
        $middleware = config('talkto.panel.route.middleware', ['web', 'auth']);
        $name = config('talkto.panel.route.name', 'talkto.panel.');

        $route = Route::prefix(is_string($prefix) ? $prefix : 'talkto')
            ->as(is_string($name) ? $name : 'talkto.panel.')
            ->middleware(is_array($middleware) ? $middleware : [$middleware]);

        if (is_string($domain) && $domain !== '') {
            $route->domain($domain);
        }

        $route->group(__DIR__.'/../routes/panel.php');
    }

    private function registerRouteRateLimiter(): void
    {
        if (! (bool) config('talkto.routes.rate_limit.enabled', true)) {
            return;
        }

        $name = config('talkto.routes.rate_limit.name', 'talkto');
        $name = is_string($name) && $name !== '' ? $name : 'talkto';

        $maxAttempts = (int) config('talkto.routes.rate_limit.max_attempts', 120);
        $maxAttempts = $maxAttempts > 0 ? $maxAttempts : 120;

        $decayMinutes = (int) config('talkto.routes.rate_limit.decay_minutes', 1);
        $decayMinutes = $decayMinutes > 0 ? $decayMinutes : 1;

        RateLimiter::for($name, function (Request $request) use ($maxAttempts, $decayMinutes): Limit {
            $source = $request->header('X-Talkto-Source') ?: $request->input('source');
            $key = is_string($source) && $source !== ''
                ? 'source:'.$source
                : 'ip:'.$request->ip();

            return Limit::perMinute($maxAttempts, $decayMinutes)->by($key);
        });
    }
}
