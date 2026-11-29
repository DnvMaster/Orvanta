<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DealController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:5,1')->name('login.store');
});

Route::middleware(['auth', 'active'])->prefix('password/initial')->name('password.initial.')->group(function () {
    Route::get('/', [EmployeeController::class, 'editInitialPassword'])->name('edit');
    Route::put('/', [EmployeeController::class, 'updateInitialPassword'])->name('update');
});

Route::middleware(['auth', 'active', 'password.changed'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::prefix('tasks')->name('tasks.')->controller(TaskController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        // Корзина должна находиться до динамических маршрутов.
        Route::get('/trash', 'trash')->name('trash');
        Route::post('/', 'store')->name('store');
        Route::get('/{task}/edit', 'edit')->name('edit');
        Route::put('/{task}', 'update')->name('update');
        Route::delete('/{task}', 'destroy')->name('destroy');
        Route::post('/{task}/restore', 'restore')->whereNumber('task')->name('restore');
        Route::post('/{task}/start', 'start')->name('start');
        Route::post('/{task}/submit-for-review', 'submitForReview')->name('submit-for-review');
        Route::post('/{task}/approve', 'approve')->name('approve');
        Route::post('/{task}/request-changes', 'requestChanges')->name('request-changes');
    });

    Route::prefix('profile')->name('profile.')->group(function () {
        Route::get('/', [EmployeeController::class, 'editProfile'])->name('edit');
        Route::put('/', [EmployeeController::class, 'updateProfile'])->name('update');
        Route::put('/password', [EmployeeController::class, 'updatePassword'])->name('password.update');
    });

    Route::prefix('employees')->name('employees.')->middleware('admin')->group(function () {
        Route::get('/', [EmployeeController::class, 'index'])->name('index');
        Route::get('/create', [EmployeeController::class, 'create'])->name('create');
        Route::post('/', [EmployeeController::class, 'store'])->name('store');
        Route::get('/{employee}/edit', [EmployeeController::class, 'edit'])->name('edit');
        Route::put('/{employee}', [EmployeeController::class, 'update'])->name('update');
        Route::delete('/{employee}', [EmployeeController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('deals')->name('deals.')->group(function () {
        Route::get('/', [DealController::class, 'index'])->name('index');
        Route::get('/create', [DealController::class, 'create'])->name('create');
        Route::post('/', [DealController::class, 'store'])->name('store');
        Route::get('/{deal}/edit', [DealController::class, 'edit'])->name('edit');
        Route::put('/{deal}', [DealController::class, 'update'])->name('update');
        Route::get('/{deal}', [DealController::class, 'show'])->name('show');
    });

    Route::prefix('departments')->name('departments.')->middleware('admin')->controller(DepartmentController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{department}/edit', 'edit')->name('edit');
        Route::put('/{department}', 'update')->name('update');
        Route::delete('/{department}', 'destroy')->name('destroy');
    });

    Route::prefix('users')->name('users.')->middleware('admin')->controller(UserController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{user}/edit', 'edit')->name('edit');
        Route::put('/{user}', 'update')->name('update');
        Route::delete('/{user}', 'destroy')->name('destroy');
    });

    Route::resource('companies', CompanyController::class);
    Route::get('contacts/search', [ContactController::class, 'search'])->name('contacts.search');
    Route::post('contacts/quick-store', [ContactController::class, 'quickStore'])->name('contacts.quick-store');
    Route::resource('contacts', ContactController::class);
    Route::resource('roles', RoleController::class)->except(['show'])->middleware('admin');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
});
