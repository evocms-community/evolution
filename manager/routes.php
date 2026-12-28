<?php

use Illuminate\Support\Facades\Route;

if (request()->query('files_api') === 'v1') {
    Route::match(['GET', 'POST'], '/', 'ManagerFileApi@handle')
        ->withoutMiddleware(\EvolutionCMS\Middleware\Manager::class);
} else {
    Route::match(['GET', 'POST'], '/', 'Actions@handleAction');
}
