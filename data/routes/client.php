<?php

use Illuminate\Support\Facades\Route;
use Pterodactyl\BlueprintFramework\Extensions\smartcrashloganalyzer\CrashAnalyzerController;

require_once __DIR__ . '/../private/services/LogAnalyzerService.php';
require_once __DIR__ . '/../private/controllers/CrashAnalyzerController.php';

Route::prefix('/servers/{uuid}')->group(function () {
    Route::get('/reports', [CrashAnalyzerController::class, 'reports']);
    Route::post('/analyze', [CrashAnalyzerController::class, 'analyze']);
    Route::patch('/reports/{id}/resolve', [CrashAnalyzerController::class, 'resolve'])->whereNumber('id');
    Route::delete('/reports', [CrashAnalyzerController::class, 'clearHistory']);
});

Route::get('/admin/stats', [CrashAnalyzerController::class, 'adminStats']);