<?php

namespace EvolutionCMS\Providers;

use EvolutionCMS\Interfaces\CurrentUserActionsInterface;
use EvolutionCMS\Interfaces\CurrentUserRepositoryInterface;
use EvolutionCMS\Interfaces\CurrentUserSessionInterface;
use EvolutionCMS\Services\CurrentUser;
use EvolutionCMS\Services\CurrentUser\EloquentRepository;
use EvolutionCMS\Services\CurrentUser\SessionStore;
use EvolutionCMS\Services\CurrentUser\UserManagerActions;
use Illuminate\Support\ServiceProvider;
use Throwable;

class CurrentUserServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {
        $this->app->singleton(CurrentUserSessionInterface::class, SessionStore::class);
        $this->app->singleton(CurrentUserRepositoryInterface::class, EloquentRepository::class);
        $this->app->singleton(CurrentUserActionsInterface::class, UserManagerActions::class);

        $this->app->bind(CurrentUser::class, function ($app) {
            $ttl = $app['config']->get('current_user.ttl', 300);

            return new CurrentUser(
                $app->make(CurrentUserSessionInterface::class),
                $app->make(CurrentUserRepositoryInterface::class),
                $app->make(CurrentUserActionsInterface::class),
                null,
                is_numeric($ttl) ? (int) $ttl : 300
            );
        });

        $this->app->alias(CurrentUser::class, 'CurrentUser');
    }

    /**
     * Register event listeners.
     *
     * @return void
     */
    public function boot()
    {
        $this->app['events']->listen('evolution.OnUserLogin', function ($params = []) {
            $userId = (int) ($params['userid'] ?? 0);

            if ($userId <= 0) {
                return;
            }

            $context = $this->loginContext($userId);

            if ($context === null) {
                return;
            }

            try {
                // The user manager has already written the session at this
                // point, so force a snapshot instead of waiting for the TTL.
                $this->app->make(CurrentUser::class)->refresh($context);
            } catch (Throwable $exception) {
                // A failed snapshot must not break the login flow.
            }
        });

        $this->app['events']->listen('evolution.OnUserLogout', function () {
            $session = $this->app->make(CurrentUserSessionInterface::class);

            // Remove only snapshots whose flat session was destroyed. The
            // other context may still be logged in.
            foreach (['mgr', 'web'] as $context) {
                if (!$session->has($context)) {
                    $session->forget($context);
                }
            }
        });
    }

    /**
     * @param int $userId
     * @return string|null
     */
    protected function loginContext(int $userId): ?string
    {
        foreach (['mgr', 'web'] as $context) {
            if (!empty($_SESSION[$context . 'Validated'])
                && (int) ($_SESSION[$context . 'InternalKey'] ?? 0) === $userId) {
                return $context;
            }
        }

        return null;
    }
}
