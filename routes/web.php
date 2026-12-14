<?php

use App\Http\Controllers\MapController;
use App\Http\Controllers\StatsController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'home');
Route::get('/map', MapController::class)->middleware('throttle:10,1')->name('map');
Route::get('/stats', StatsController::class)->name('stats');
