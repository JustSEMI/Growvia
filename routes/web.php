<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\BackupWebController;
use App\Http\Controllers\DeviceControlController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReadingsWebController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UsersController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (! auth()->check()) {
        return redirect()->route('login');
    }

    return auth()->user()->isAdmin()
        ? redirect()->route('dashboard')
        : redirect()->route('petani.dashboard');
})->name('home');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:5,1');

    Route::get('/lupa-sandi', [PasswordResetController::class, 'create'])->name('password.request');
    Route::post('/lupa-sandi', [PasswordResetController::class, 'store'])->name('password.email')->middleware('throttle:recovery');
    Route::get('/reset-sandi/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-sandi', [PasswordResetController::class, 'update'])->name('password.update')->middleware('throttle:reset-submit');
});

Route::middleware('auth')->group(function () {
    Route::get('/notifikasi', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifikasi/dibaca', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::delete('/pengaturan/sesi', [SessionController::class, 'destroy'])->middleware(['throttle:reauthentication', 'throttle:6,1'])->name('sessions.destroy');
    Route::get('/pengaturan/sesi', [SessionController::class, 'index'])->name('sessions.index');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    Route::middleware('role:admin')->group(function () {
        Route::get('/aktivitas', [ActivityController::class, 'index'])->name('activity.index');
        Route::get('/dashboard', [ReadingsWebController::class, 'dashboard'])->name('dashboard');
        Route::get('/dashboard/riwayat', [ReadingsWebController::class, 'history'])->name('dashboard.riwayat');
        Route::get('/dashboard/riwayat/export', [ReadingsWebController::class, 'exportHistory'])->name('dashboard.riwayat.export');
        Route::get('/dashboard/api-docs', [ReadingsWebController::class, 'apiDocs'])->name('dashboard.api-docs');
        Route::get('/dashboard/mqtt', [ReadingsWebController::class, 'mqtt'])->name('dashboard.mqtt');
        Route::post('/dashboard/kontrol', [DeviceControlController::class, 'store'])->middleware('throttle:30,1')->name('dashboard.control');

        Route::prefix('dashboard/backup')->name('dashboard.backup.')->controller(BackupWebController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'run')->middleware('throttle:reauthentication')->name('run');
            Route::post('/import', 'import')->middleware('throttle:reauthentication')->name('import');
            Route::post('/jadwal', 'updateSchedule')->middleware('throttle:reauthentication')->name('schedule');
            Route::get('/{name}/download', 'download')->name('download');
            Route::post('/{name}/restore', 'restore')->middleware('throttle:reauthentication')->name('restore');
            Route::delete('/{name}', 'destroy')->middleware('throttle:reauthentication')->name('destroy');
        });

        Route::prefix('pengaturan')->name('settings.')->controller(SettingsController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::patch('/sistem', 'updateSystem')->middleware('throttle:reauthentication')->name('system');
            Route::delete('/data-sensor', 'destroyReadings')->middleware('throttle:reauthentication')->name('readings.destroy');
        });

        Route::prefix('pengguna')->name('users.')->controller(UsersController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:reauthentication')->name('store');
            Route::patch('/{user}/status', 'updateStatus')->middleware('throttle:reauthentication')->name('status');
            Route::patch('/{user}', 'update')->middleware('throttle:reauthentication')->name('update');
            Route::delete('/{user}', 'destroy')->middleware('throttle:reauthentication')->name('destroy');
        });
    });

    Route::middleware('role:user,admin')->prefix('pengaturan')->name('settings.')->controller(SettingsController::class)->group(function () {
        Route::patch('/profil', 'updateProfile')->middleware('throttle:reauthentication')->name('profile');
        Route::patch('/kata-sandi', 'updatePassword')->middleware('throttle:reauthentication')->name('password');
    });

    Route::middleware('role:user,admin')->prefix('petani')->name('petani.')->group(function () {
        Route::get('/', [ReadingsWebController::class, 'petaniDashboard'])->name('dashboard');
        Route::get('/iklim', [ReadingsWebController::class, 'petaniNode1'])->name('node1');
        Route::post('/iklim/kontrol', [DeviceControlController::class, 'storePetaniClimate'])->middleware('throttle:30,1')->name('node1.control');
        Route::get('/tanah', [ReadingsWebController::class, 'petaniNode2'])->name('node2');
        Route::post('/tanah/kontrol', [DeviceControlController::class, 'storePetaniPump'])->middleware('throttle:30,1')->name('control');
        Route::get('/pengaturan', fn () => view('petani.pengaturan'))->name('settings');
        Route::get('/edukasi', fn () => view('petani.edukasi'))->name('edukasi');
    });
});
