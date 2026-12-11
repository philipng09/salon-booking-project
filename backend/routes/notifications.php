<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\NotificationController;

Route::middleware(['auth', 'role:customer'])
    ->prefix('notifications')
    ->name('notifications.')
    ->controller(NotificationController::class)
    ->group(function () {

        Route::get('/', 'index')
            ->name('index');

        Route::get('/unread-count', 'unreadCount')
            ->name('unread-count');

        Route::patch('/read-all', 'readAll')
            ->name('read-all');

        Route::patch('/{id}/read', 'markAsRead')
            ->whereUuid('id')
            ->name('read');
    });