<?php

use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

// SEMENTARA: halaman utama. Diganti katalog di M4.
Route::get('/', fn () => view('home-sementara'))->name('shop.index');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->name('register.store');
});

Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

// SEMENTARA: dashboard admin untuk menguji role. Diganti di M2/M7.
Route::middleware(['auth', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', fn () => 'Dashboard admin (sementara)')->name('dashboard');
});