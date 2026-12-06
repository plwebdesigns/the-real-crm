<?php

use App\Http\Controllers\Api\V1\ActivityController;
use App\Http\Controllers\Api\V1\LeadController;
use App\Http\Controllers\Api\V1\LookupController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\IntakeController;
use App\Http\Middleware\AuthenticateIntakeRequest;
use App\Http\Middleware\EnsureApiUserIsActive;
use App\Http\Middleware\HonorIdempotencyKey;
use Illuminate\Support\Facades\Route;

Route::post('/intake/{endpoint}', IntakeController::class)
    ->middleware(['throttle:intake', AuthenticateIntakeRequest::class])
    ->name('intake.store');

Route::prefix('v1')
    ->name('api.v1.')
    ->middleware(['auth:sanctum', EnsureApiUserIsActive::class, 'throttle:api-v1'])
    ->group(function (): void {
        Route::get('/me', MeController::class)->name('me');

        Route::middleware('abilities:leads:read')->group(function (): void {
            Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
            Route::get('/leads/{lead}', [LeadController::class, 'show'])->whereNumber('lead')->name('leads.show');
        });

        Route::middleware(['abilities:leads:write', HonorIdempotencyKey::class])->group(function (): void {
            Route::post('/leads', [LeadController::class, 'store'])->name('leads.store');
            Route::patch('/leads/{lead}', [LeadController::class, 'update'])->whereNumber('lead')->name('leads.update');
            Route::delete('/leads/{lead}', [LeadController::class, 'destroy'])->whereNumber('lead')->name('leads.destroy');
            Route::post('/leads/{lead}/restore', [LeadController::class, 'restore'])->whereNumber('lead')->name('leads.restore');
        });

        Route::middleware('abilities:tasks:read')->group(function (): void {
            Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
            Route::get('/tasks/{task}', [TaskController::class, 'show'])->whereNumber('task')->name('tasks.show');
            Route::get('/leads/{lead}/tasks', [TaskController::class, 'indexForLead'])->whereNumber('lead')->name('leads.tasks.index');
        });

        Route::middleware(['abilities:tasks:write', HonorIdempotencyKey::class])->group(function (): void {
            Route::post('/leads/{lead}/tasks', [TaskController::class, 'store'])->whereNumber('lead')->name('leads.tasks.store');
            Route::patch('/tasks/{task}', [TaskController::class, 'update'])->whereNumber('task')->name('tasks.update');
            Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->whereNumber('task')->name('tasks.destroy');
            Route::post('/tasks/{task}/complete', [TaskController::class, 'complete'])->whereNumber('task')->name('tasks.complete');
            Route::post('/tasks/{task}/reopen', [TaskController::class, 'reopen'])->whereNumber('task')->name('tasks.reopen');
        });

        Route::middleware('abilities:activities:read')->group(function (): void {
            Route::get('/leads/{lead}/activities', [ActivityController::class, 'index'])->whereNumber('lead')->name('leads.activities.index');
            Route::get('/activities/{activity}', [ActivityController::class, 'show'])->whereNumber('activity')->name('activities.show');
        });

        Route::middleware(['abilities:activities:write', HonorIdempotencyKey::class])->group(function (): void {
            Route::post('/leads/{lead}/activities', [ActivityController::class, 'store'])->whereNumber('lead')->name('leads.activities.store');
            Route::patch('/activities/{activity}', [ActivityController::class, 'update'])->whereNumber('activity')->name('activities.update');
            Route::delete('/activities/{activity}', [ActivityController::class, 'destroy'])->whereNumber('activity')->name('activities.destroy');
        });

        Route::middleware('abilities:sales:read')->group(function (): void {
            Route::get('/sales', [SaleController::class, 'index'])->name('sales.index');
            Route::get('/sales/{sale}', [SaleController::class, 'show'])->whereNumber('sale')->name('sales.show');
        });

        Route::match(['post', 'put', 'patch', 'delete'], '/sales', fn () => response()->json([
            'message' => 'Sales are read-only.',
        ], 405))->name('sales.writes');

        Route::match(['post', 'put', 'patch', 'delete'], '/sales/{sale}', fn () => response()->json([
            'message' => 'Sales are read-only.',
        ], 405))->whereNumber('sale')->name('sales.record-writes');

        Route::middleware('abilities:lookups:read')->group(function (): void {
            Route::get('/lead-statuses', [LookupController::class, 'leadStatuses'])->name('lead-statuses.index');
            Route::get('/lead-sources', [LookupController::class, 'leadSources'])->name('lead-sources.index');
            Route::get('/sale-statuses', [LookupController::class, 'saleStatuses'])->name('sale-statuses.index');
            Route::get('/agents', [LookupController::class, 'agents'])->name('agents.index');
            Route::get('/locations', [LookupController::class, 'locations'])->name('locations.index');
        });
    });
