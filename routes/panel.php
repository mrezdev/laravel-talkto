<?php

use Illuminate\Support\Facades\Route;
use Mrezdev\LaravelTalkto\Http\Controllers\Panel\TalktoPanelConnectionsController;
use Mrezdev\LaravelTalkto\Http\Controllers\Panel\TalktoPanelController;
use Mrezdev\LaravelTalkto\Http\Controllers\Panel\TalktoPanelDeadLetterActionsController;
use Mrezdev\LaravelTalkto\Http\Controllers\Panel\TalktoPanelMessageActionsController;
use Mrezdev\LaravelTalkto\Http\Controllers\Panel\TalktoPanelMessageRecoveryController;
use Mrezdev\LaravelTalkto\Http\Controllers\Panel\TalktoPanelMessagesController;
use Mrezdev\LaravelTalkto\Support\Panel\TalktoPanelRecoveryHeaders;
use Mrezdev\LaravelTalkto\Support\Panel\TalktoPanelRecoverySession;

Route::get('/', [TalktoPanelController::class, 'index'])->name('index');
Route::get('/messages', [TalktoPanelMessagesController::class, 'index'])->name('messages.index');
Route::post('/messages/{message}/retry', [TalktoPanelMessageActionsController::class, 'retry'])->name('messages.retry');
Route::get('/messages/{message}/trace', [TalktoPanelMessageActionsController::class, 'trace'])->name('messages.trace');
Route::get('/messages/{message}/callback-status', [TalktoPanelMessageActionsController::class, 'callbackStatus'])->name('messages.callback-status');
Route::middleware(['web', TalktoPanelRecoverySession::class])->group(function (): void {
    $routes = [
        Route::get('/messages/{message}/recovery', [TalktoPanelMessageRecoveryController::class, 'show'])->name('messages.recovery.show'),
        Route::post('/messages/{message}/recovery/inspect', [TalktoPanelMessageRecoveryController::class, 'inspect'])->name('messages.recovery.inspect'),
        Route::post('/messages/{message}/recovery/execute', [TalktoPanelMessageRecoveryController::class, 'execute'])->name('messages.recovery.execute'),
    ];

    foreach ($routes as $route) {
        // Apply no-store to failures in inherited authentication and web middleware too.
        $route->setAction([
            ...$route->getAction(),
            'middleware' => [TalktoPanelRecoveryHeaders::class, ...$route->middleware()],
        ]);
    }
});
Route::get('/messages/{message}', [TalktoPanelMessagesController::class, 'show'])->name('messages.show');
Route::post('/dead-letters/{deadLetter}/reprocess', [TalktoPanelDeadLetterActionsController::class, 'reprocess'])->name('dead-letters.reprocess');
Route::get('/connections', [TalktoPanelConnectionsController::class, 'index'])->name('connections.index');
Route::post('/connections/{direction}/{service}/check', [TalktoPanelConnectionsController::class, 'check'])->name('connections.check');
