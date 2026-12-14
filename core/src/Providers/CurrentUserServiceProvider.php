<?php

namespace EvolutionCMS\Providers;

use EvolutionCMS\Interfaces\CurrentUserActionsInterface;
use EvolutionCMS\Interfaces\CurrentUserRepositoryInterface;
use EvolutionCMS\Interfaces\CurrentUserSessionInterface;
use EvolutionCMS\Services\CurrentUser;
use EvolutionCMS\Services\CurrentUser\SessionStore;
use EvolutionCMS\Services\CurrentUser\UserManagerActions;
use EvolutionCMS\Services\CurrentUser\UserManagerRepository;
use Illuminate\Support\ServiceProvider;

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
        $this->app->singleton(CurrentUserRepositoryInterface::class, UserManagerRepository::class);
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
}
