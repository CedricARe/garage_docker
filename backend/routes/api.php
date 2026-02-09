<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\VoitureController;
use App\Http\Controllers\Api\SyncController;

Route::post('/sync/firebase-to-postgres', [SyncController::class, 'syncFromFirebase']);

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
Route::get('/clients/{id}/voitures', [VoitureController::class, 'getByClient']);
// Routes d'authentification
Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/update-fcm-token', [AuthController::class, 'updateFcmToken']);
});
