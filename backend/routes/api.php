<?php

use App\Http\Controllers\AlbumController;
use App\Http\Controllers\AlexaController;
use App\Http\Controllers\ApartmentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PhotoController;
use App\Http\Controllers\RadioController;
use App\Http\Controllers\RentalPanelController;
use App\Http\Controllers\TripController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Public routes
Route::get('/trips', [TripController::class, 'index']);
Route::get('/trips/{trip}', [TripController::class, 'show']);
Route::get('/trips/{trip}/points', [TripController::class, 'points']);

// Authentication
Route::post('/login', [AuthController::class, 'login']);
Route::post('/alexa', AlexaController::class)->middleware('throttle:60,1');

// Protected routes
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);

    // Albums
    Route::apiResource('albums', AlbumController::class);
    Route::get('/albums/{album}/photos', [PhotoController::class, 'index']);
    Route::post('/albums/{album}/photos', [PhotoController::class, 'store']);
    Route::put('/photos/{photo}/category', [PhotoController::class, 'updateCategory']);
    Route::delete('/photos/{photo}', [PhotoController::class, 'destroy']);

    // Radios
    Route::apiResource('radios', RadioController::class)->except(['show']);
    Route::put('/radios/{radio}/favorite', [RadioController::class, 'toggleFavorite']);

    // Apartments / Bookings / Payments
    Route::get('/agenda', [ApartmentController::class, 'agenda']);
    Route::apiResource('apartments', ApartmentController::class);
    Route::post('/apartments/{apartment}/sync-airbnb', [ApartmentController::class, 'syncAirbnb']);
    Route::get('/apartments/{apartment}/bookings', [BookingController::class, 'index']);
    Route::post('/apartments/{apartment}/bookings', [BookingController::class, 'store']);
    Route::apiResource('bookings', BookingController::class)->only(['show', 'update', 'destroy']);
    Route::post('/bookings/{booking}/payments', [PaymentController::class, 'store']);
    Route::delete('/payments/{payment}', [PaymentController::class, 'destroy']);

    // Painel simples da Vó (kitnets)
    Route::get('/kitnets/hoje', [RentalPanelController::class, 'today']);
    Route::get('/kitnets/numeros', [RentalPanelController::class, 'finance']);
    Route::get('/kitnets/planilha', [RentalPanelController::class, 'export']);
    Route::get('/kitnets/relatorio-pdf', [RentalPanelController::class, 'reportPdf']);
    Route::get('/kitnets/planilha-ano', [RentalPanelController::class, 'yearSheet']);
    Route::post('/kitnets/{apartment}/alugar', [RentalPanelController::class, 'rent']);
    Route::post('/kitnets/{apartment}/vagar', [RentalPanelController::class, 'vacate']);
    Route::post('/kitnets/{apartment}/receber', [RentalPanelController::class, 'receive']);
    Route::get('/kitnets/reservas/{booking}/kits-livres', [RentalPanelController::class, 'freeKits']);
    Route::post('/kitnets/reservas/{booking}/trocar-kit', [RentalPanelController::class, 'move']);
});
