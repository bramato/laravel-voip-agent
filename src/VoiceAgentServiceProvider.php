<?php

namespace Bramato\VoiceAgent;

use Bramato\VoiceAgent\Commands\Doctor;
use Bramato\VoiceAgent\Commands\ImportCdr;
use Bramato\VoiceAgent\Commands\Listen;
use Bramato\VoiceAgent\Commands\Maintain;
use Bramato\VoiceAgent\Commands\TestCall;
use Bramato\VoiceAgent\Contracts\AgentProfileResolver;
use Bramato\VoiceAgent\Contracts\SidebandTransport;
use Bramato\VoiceAgent\Contracts\TenantResolver;
use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Drivers\AmpSideband;
use Bramato\VoiceAgent\Setup\RuntimeConfiguration;
use Bramato\VoiceAgent\Setup\RuntimeProfiles;
use Bramato\VoiceAgent\Setup\SetupController;
use Bramato\VoiceAgent\Setup\SetupStore;
use Bramato\VoiceAgent\Support\ConfirmBriefing;
use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\Support\ElevenLabsTools;
use Bramato\VoiceAgent\Support\Inbox;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class VoiceAgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/voice-agent.php', 'voice-agent');

        foreach ([
            'tenant' => TenantResolver::class,
            'configuration' => VoiceConfigurationResolver::class,
            'profile' => AgentProfileResolver::class,
        ] as $key => $contract) {
            $this->app->bind($contract, fn ($app) => $app->make($app['config']["voice-agent.contracts.$key"]));
        }

        $this->app->singleton(SetupStore::class);
        $this->app->extend(VoiceConfigurationResolver::class, fn ($base, $app) => new RuntimeConfiguration($base, $app->make(SetupStore::class)));
        $this->app->extend(AgentProfileResolver::class, fn ($base, $app) => new RuntimeProfiles($base, $app->make(SetupStore::class)));
        $this->app->bindIf(SidebandTransport::class, AmpSideband::class);
        $this->app->bindIf(VoiceService::class);
    }

    public function boot(): void
    {
        if (!$this->app->routesAreCached()) {
            $this->routes();
        }
        if (!$this->app->runningInConsole()) {
            return;
        }

        $this->publishes([__DIR__.'/../config/voice-agent.php' => config_path('voice-agent.php')], 'voice-agent-config');
        $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'voice-agent-migrations');
        $this->commands([Doctor::class, ImportCdr::class, Listen::class, Maintain::class, TestCall::class]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('voice-agent:maintain')->everyMinute()->withoutOverlapping(5);
        });
        Queue::looping(function (Looping $event): void {
            if ($event->connectionName !== config('voice-agent.queue_connection')) {
                return;
            }

            foreach (explode(',', (string) $event->queue) as $queue) {
                if (in_array($queue, [config('voice-agent.queue'), config('voice-agent.inbound_queue')], true)) {
                    Cache::store(config('voice-agent.cache_store'))->put('voice-agent:worker:'.$queue, Data::now()->timestamp, 60);
                }
            }
        });
    }

    private function routes(): void
    {
        Route::post('api/voice-agent/setup', SetupController::class)
            ->middleware(config('voice-agent.setup.middleware', ['web', 'auth']))
            ->name('voice-agent.setup');
        Route::prefix('webhooks/voice-agent')->group(function (): void {
            Route::post('openai/{account?}', [Inbox::class, 'openAi'])->name('voice-agent.webhook.openai');
            Route::post('elevenlabs/{account}', [Inbox::class, 'elevenLabs'])->name('voice-agent.webhook.elevenlabs');
            Route::post('elevenlabs/{account}/tools/{agent}/{tool}', ElevenLabsTools::class)->name('voice-agent.elevenlabs.tool');
        });
        Route::post('voice-agent/calls/{call}/confirm', ConfirmBriefing::class)
            ->middleware(config('voice-agent.confirmation_middleware'))
            ->where('call', '[0-9A-HJKMNP-TV-Z]{26}')
            ->name('voice-agent.briefing.confirm');
    }
}
