<?php

use App\Http\Controllers\Api\AccessAssignmentController;
use App\Http\Controllers\Api\AccessStaffingController;
use App\Http\Controllers\Api\AccessStateController;
use App\Http\Controllers\Api\AccountStatusController;
use App\Http\Controllers\Api\MeModulesController;
use App\Http\Controllers\Api\ModuleRolesController;
use App\Http\Controllers\Zitadel\ClaimsController;
use App\Http\Controllers\Zitadel\EdulogIntentController;
use App\Http\Controllers\Zitadel\EventsController;
use Illuminate\Support\Facades\Route;

// Aufrufe aus Zitadel (Actions v2), signiert mit ZITADEL-Signature – kein Token, eigenes Abruflimit
Route::prefix('v1/zitadel')->middleware('throttle:api')->group(function () {
    Route::post('claims', ClaimsController::class)->middleware('zitadel.signature:claims');
    Route::post('edulog-intent', EdulogIntentController::class)->middleware('zitadel.signature:intent');
    Route::post('events', EventsController::class)->middleware('zitadel.signature:events');
});

// S7 (#64): Module der angemeldeten Person – Access-Token der Person aus Zitadel (Bearer)
Route::get('v1/me/modules', MeModulesController::class)->middleware('throttle:api');

// Bestandsabgleich (#92, KONZEPT-BESTANDSABGLEICH §4.1): Dienst-Token einer Instanz (#91); eigene Begrenzung je Instanz
Route::post('v1/accounts/status', AccountStatusController::class)
    ->middleware(['eduksx.service-token:ident:accounts.status', 'ident.instance']);

// Sperr- und Sicherheitsversionsstand (E52), Herkunft einer Zuweisung (E53) (#36, Architektur KONZEPT-IDENT IA1–IA6): Dienst-Token einer Instanz
Route::get('v1/access/state', AccessStateController::class)
    ->middleware(['eduksx.service-token:ident:access.state', 'ident.instance']);
Route::get('v1/access/assignments/{assignment}', AccessAssignmentController::class)
    ->middleware(['eduksx.service-token:ident:access.assignments', 'ident.instance']);
Route::post('v1/access/staffing', AccessStaffingController::class)
    ->middleware(['eduksx.service-token:ident:access.staffing', 'ident.instance']);

// Rollen eines Moduls im Modul vergeben (#183, KONZEPT-ROLLEN §8m VM7, VM8): Personen abfragen, Schritt anstossen, Ergebnis holen
Route::prefix('v1/access/module-roles')->middleware(['eduksx.service-token:ident:access.module_roles', 'ident.instance'])->group(function () {
    Route::post('people', [ModuleRolesController::class, 'people']);
    Route::post('steps', [ModuleRolesController::class, 'start']);
    Route::get('steps/{step}', [ModuleRolesController::class, 'result'])->whereUuid('step');
});
