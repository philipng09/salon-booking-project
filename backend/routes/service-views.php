<?php

use App\Http\Controllers\ServiceViewController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'web',
    'auth',
    'role:customer',
    'throttle:60,1',
])->group(function () {
    Route::get('/service-views', [
        ServiceViewController::class,
        'index',
    ])->name('service-views.index');

    Route::post('/service-views', [
        ServiceViewController::class,
        'store',
    ])->name('service-views.store');
});
