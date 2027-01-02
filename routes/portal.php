<?php

use App\Http\Controllers\Portal\AssignmentsController;
use App\Http\Controllers\Portal\AuditController;
use App\Http\Controllers\Portal\HomeController;
use App\Http\Controllers\Portal\ImportController;
use App\Http\Controllers\Portal\InfoController;
use App\Http\Controllers\Portal\InvitationsController;
use App\Http\Controllers\Portal\LoginController;
use App\Http\Controllers\Portal\MembersListController;
use App\Http\Controllers\Portal\ModuleRolesController;
use App\Http\Controllers\Portal\ModulesController;
use App\Http\Controllers\Portal\OperatorController;
use App\Http\Controllers\Portal\OperatorModulesController;
use App\Http\Controllers\Portal\OperatorOrganizationsController;
use App\Http\Controllers\Portal\OperatorPeopleController;
use App\Http\Controllers\Portal\OperatorPlatformController;
use App\Http\Controllers\Portal\OwnRolesController;
use App\Http\Controllers\Portal\PasskeysController;
use App\Http\Controllers\Portal\PeopleController;
use App\Http\Controllers\Portal\ProposalsController;
use App\Http\Controllers\Portal\TransitionController;
use App\Http\Controllers\Portal\TransitionListController;
use App\Portal\InfoPages;
use EduKSX\Core\Access\AccessAdministration;
use Illuminate\Support\Facades\Route;

// Portal (#150): einziger Teil von Ident mit Sitzung. Ohne IDENT_PORTAL_ENABLED antwortet jede Seite mit 404. Jede
// GET-Route steht in App\Portal\PortalSitemap. Die Rechte prüft die Route, die Regeln je Schritt der Dienst dahinter.

$module = '[a-z][a-z0-9_-]{0,59}';
$right = fn (string ...$rights): string => 'portal:school'.($rights === [] ? '' : ','.implode(',', $rights));

// Ohne Anmeldung
Route::get('sitemap', [InfoController::class, 'sitemap'])->name('sitemap');
Route::get('info/{seite}', [InfoController::class, 'show'])->whereIn('seite', array_keys(InfoPages::PAGES))->name('info');

Route::get('anmelden', [LoginController::class, 'show'])->name('login');
Route::post('abmelden', [LoginController::class, 'logout'])->name('logout');
Route::middleware('throttle:portal-login')->group(function () {
    Route::get('anmelden/start', [LoginController::class, 'start'])->name('login.start');
    Route::get('anmelden/rueckkehr', [LoginController::class, 'callback'])->name('callback');
    Route::get('bestaetigen', [LoginController::class, 'confirm'])->middleware('portal:person')->name('confirm');
});

// Eingeladene Person (EL3–EL5): Der Schlüssel steht hinter «#» und kommt erst mit dem Formular
Route::get('einladung', [InvitationsController::class, 'show'])->name('invitation');
Route::middleware('throttle:portal-invitation')->group(function () {
    Route::post('einladung', [InvitationsController::class, 'redeem'])->name('invitation.redeem');
    Route::post('einladung/annehmen', [InvitationsController::class, 'accept'])->name('invitation.accept');
    Route::post('einladung/spaeter', [InvitationsController::class, 'later'])->name('invitation.later');
    Route::post('einladung/ablehnen', [InvitationsController::class, 'decline'])->name('invitation.decline');
});

// Übertritt (#37, UT14): Bestätigen, was die Registry übergab; Einlösecode hinter «#». Recht, Schule und Passkey prüft der Controller
Route::prefix('uebertritt')->name('transition.')->group(function () {
    Route::get('bestaetigen', [TransitionController::class, 'confirm'])->name('confirm');
    Route::get('einloesen', [TransitionController::class, 'redeem'])->name('redeem');
    Route::middleware('portal:person')->group(function () {
        Route::post('bestaetigen', [TransitionController::class, 'store'])->name('store');
        Route::post('abbrechen', [TransitionController::class, 'cancel'])->name('cancel');
        Route::post('einloesen', [TransitionController::class, 'claim'])->middleware('throttle:portal-redeem')->name('claim');
        Route::post('vorschlaege/{claim}/zurueckziehen', [TransitionController::class, 'withdraw'])->whereUuid('claim')->name('withdraw');
    });
});

// Vorschläge aus einem Modul (#159, UE2): die Übergabe bestätigen. Recht, Schule und Passkey prüft der Controller
Route::prefix('uebernahme')->name('takeover.')->group(function () {
    Route::get('/', [ProposalsController::class, 'takeover'])->name('confirm');
    Route::middleware('portal:person')->group(function () {
        Route::post('/', [ProposalsController::class, 'accept'])->name('store');
        Route::post('abbrechen', [ProposalsController::class, 'cancel'])->name('cancel');
    });
});

// Eigener Bereich
Route::middleware('portal:person')->group(function () {
    Route::get('/', [HomeController::class, 'show'])->name('home');
    Route::post('schule-waehlen', [HomeController::class, 'choose'])->name('choose');
});

// Schule verwalten
Route::prefix('schule')->group(function () use ($module, $right) {
    Route::get('/', [PeopleController::class, 'overview'])->middleware($right())->name('school');

    Route::middleware($right(AccessAdministration::ASSIGNMENTS_READ))->group(function () {
        Route::get('personen', [PeopleController::class, 'index'])->name('people');
        Route::post('personen', [PeopleController::class, 'index'])->name('people.search');   // Namen nie in der Adresse
        Route::get('personen/{membership}', [PeopleController::class, 'show'])->whereUuid('membership')->name('person');
        Route::get('betrieb', [AuditController::class, 'operator'])->name('operator-steps');
    });
    Route::get('rollen', [AssignmentsController::class, 'roles'])->middleware($right(AccessAdministration::ROLES_READ))->name('roles');
    Route::middleware($right(AccessAdministration::MAPPINGS_READ))->group(function () use ($module) {
        Route::get('module', [ModulesController::class, 'index'])->name('modules');
        Route::get('module/{module}', [ModulesController::class, 'show'])->where('module', $module)->name('module');
        Route::get('passkey-pflicht', [PasskeysController::class, 'index'])->name('passkeys');
    });
    // «Stand neu lesen» nur mit Admin-Recht (PD4)
    Route::post('passkey-pflicht/lesen', [PasskeysController::class, 'refresh'])->middleware($right(AccessAdministration::ROLES_UPDATE))->name('passkeys.refresh');
    // Zustimmung zur Liste der Schulgemeinden (#244, IA17): nur mit Admin-Recht
    Route::middleware($right(AccessAdministration::ROLES_UPDATE))->group(function () {
        Route::get('uebertritt-liste', [TransitionListController::class, 'index'])->name('transition-list');
        Route::post('uebertritt-liste', [TransitionListController::class, 'update'])->name('transition-list.update');
    });
    Route::get('zuordnungen/{configuration}', [ModulesController::class, 'configuration'])->middleware($right(AccessAdministration::MAPPINGS_READ, AccessAdministration::APPROVALS_REVIEW))
        ->whereUuid('configuration')->name('config');
    Route::get('antraege', [AssignmentsController::class, 'requests'])->middleware($right(AccessAdministration::APPROVALS_REVIEW))->name('requests');
    // Im Modul vergebene Rollen (#183): Wer welchen Schritt darf, prüft App\Access\ModuleRoles
    Route::middleware($right(AccessAdministration::ASSIGNMENTS_READ, AccessAdministration::APPROVALS_REVIEW))->group(function () use ($module) {
        Route::get('modulrollen', [ModuleRolesController::class, 'index'])->name('module-roles');
        Route::post('modulrollen/{kind}/{id}/{action}', [ModuleRolesController::class, 'act'])->whereIn('kind', ['zuweisung', 'aussetzung'])->whereUuid('id')
            ->whereIn('action', ['approve', 'reject', 'withdraw'])->name('module-roles.act');
        Route::post('modulrollen/{module}/sichten', [ModuleRolesController::class, 'sight'])->where('module', $module)->name('module-roles.sight');
    });
    Route::get('ueberpruefung', [AssignmentsController::class, 'reviews'])->middleware($right(AccessAdministration::REVIEWS_MANAGE))->name('reviews');
    Route::middleware($right(AccessAdministration::AUDIT_READ))->group(function () {
        Route::get('protokoll', [AuditController::class, 'index'])->name('audit');
        Route::post('protokoll/zweck', [AuditController::class, 'purpose'])->name('audit.purpose');
    });

    Route::middleware($right(AccessAdministration::ASSIGNMENTS_CREATE))->group(function () {
        Route::post('personen/{membership}/bestaetigen', [PeopleController::class, 'confirm'])->whereUuid('membership')->name('people.confirm');
        Route::post('personen/{membership}/ablehnen', [PeopleController::class, 'reject'])->whereUuid('membership')->name('people.reject');
        Route::post('personen/{membership}/rollen', [AssignmentsController::class, 'store'])->whereUuid('membership')->name('assignments.store');
        Route::get('vorschlaege', [ProposalsController::class, 'index'])->name('proposals');
        Route::post('vorschlaege/{proposal}/bestaetigen', [ProposalsController::class, 'confirm'])->whereUuid('proposal')->name('proposals.confirm');
        Route::post('vorschlaege/{proposal}/ablehnen', [ProposalsController::class, 'reject'])->whereUuid('proposal')->name('proposals.reject');
        Route::get('import', [ImportController::class, 'show'])->name('import');
        Route::post('import', [ImportController::class, 'run'])->name('import.run');
        Route::get('einladungen', [InvitationsController::class, 'index'])->name('invitations');
        Route::post('einladungen', [InvitationsController::class, 'store'])->name('invitations.store');
        Route::post('einladungen/{invitation}/zurueckziehen', [InvitationsController::class, 'withdraw'])->whereUuid('invitation')->name('invitations.withdraw');
    });
    // Neue Liste vergleichen (#260, SL4); ob ein Antrag genehmigt werden darf, prüft der Controller
    Route::middleware($right(AccessAdministration::ASSIGNMENTS_REVOKE))->group(function () {
        Route::get('austritte', [MembersListController::class, 'index'])->name('members-list');
        Route::post('austritte', [MembersListController::class, 'compare'])->name('members-list.compare');
        Route::post('austritte/entziehen', [MembersListController::class, 'remove'])->name('members-list.remove');
        Route::post('austritte/{removal}/{action}', [MembersListController::class, 'decide'])->whereUuid('removal')->whereIn('action', ['approve', 'reject'])->name('members-list.decide');
    });
    Route::post('personen/{membership}/verlaengern', [PeopleController::class, 'extend'])->middleware($right(AccessAdministration::REVIEWS_MANAGE))->whereUuid('membership')->name('people.extend');
    Route::post('personen/{membership}/entziehen', [PeopleController::class, 'revoke'])->middleware($right(AccessAdministration::ASSIGNMENTS_REVOKE))->whereUuid('membership')->name('people.revoke');
    // je Aktion ein anderes Recht: prüft PortalAssignments
    Route::post('zuweisungen/{assignment}/{action}', [AssignmentsController::class, 'act'])->middleware($right())->whereUuid('assignment')
        ->whereIn('action', ['approve', 'reject', 'suspend', 'resume', 'revoke', 'review', 'renew'])->name('assignments.act');

    Route::middleware($right(AccessAdministration::ROLES_CREATE))->group(function () {
        Route::post('rollen', [OwnRolesController::class, 'store'])->name('roles.store');
        Route::get('rollen/import', [OwnRolesController::class, 'importForm'])->name('roles.import');
        Route::post('rollen/import', [OwnRolesController::class, 'import'])->name('roles.import.run');
    });
    Route::post('rollen/{role}/umbenennen', [OwnRolesController::class, 'rename'])->middleware($right(AccessAdministration::ROLES_UPDATE))->where('role', '[a-z0-9_.-]{1,120}')->name('roles.rename');
    Route::post('rollen/{role}/archivieren', [OwnRolesController::class, 'archive'])->middleware($right(AccessAdministration::ROLES_ARCHIVE))->where('role', '[a-z0-9_.-]{1,120}')->name('roles.archive');
    Route::post('module/{module}', [ModulesController::class, 'draft'])->middleware($right(AccessAdministration::MAPPINGS_UPDATE))->where('module', $module)->name('module.draft');
    Route::post('zuordnungen/{configuration}/{action}', [ModulesController::class, 'act'])->middleware($right())->whereUuid('configuration')
        ->whereIn('action', ['submit', 'publish', 'discard', 'approve', 'reject'])->name('config.act');
});

// Betrieb (#188)
Route::prefix('betrieb')->name('operator')->middleware('portal:operator')->group(function () use ($module) {
    Route::get('/', [OperatorController::class, 'overview']);
    Route::name('.')->group(function () use ($module) {
        Route::get('konten', [OperatorController::class, 'accounts'])->name('accounts');
        Route::post('konten', [OperatorController::class, 'accounts'])->name('accounts.search');   // E-Mail-Adressen nie in der Adresse
        Route::get('angaben', [OperatorController::class, 'settings'])->name('settings');
        Route::post('angaben', [OperatorController::class, 'saveSettings'])->name('settings.save');

        Route::get('schulen', [OperatorOrganizationsController::class, 'index'])->name('organizations');
        Route::post('schulen', [OperatorOrganizationsController::class, 'store'])->name('organizations.store');
        Route::prefix('schulen/{organization}')->whereUuid('organization')->group(function () {
            Route::get('/', [OperatorOrganizationsController::class, 'show'])->name('organization');
            Route::post('/', [OperatorOrganizationsController::class, 'update'])->name('organization.update');
            Route::post('schreibweisen', [OperatorOrganizationsController::class, 'addAlias'])->name('organization.alias');
            Route::post('schreibweisen/{alias}/entfernen', [OperatorOrganizationsController::class, 'removeAlias'])->whereUuid('alias')->name('organization.alias.remove');
            Route::post('portal', [OperatorOrganizationsController::class, 'portal'])->name('organization.portal');
            Route::get('erste-admin-person', [OperatorOrganizationsController::class, 'firstAdmin'])->name('first-admin');
            Route::post('erste-admin-person', [OperatorOrganizationsController::class, 'actFirstAdmin'])->name('first-admin.act');
        });

        Route::get('module', [OperatorModulesController::class, 'index'])->name('modules');
        Route::post('module', [OperatorModulesController::class, 'store'])->name('modules.store');
        Route::prefix('module/{module}')->where(['module' => $module])->group(function () {
            Route::get('/', [OperatorModulesController::class, 'show'])->name('module');
            Route::post('auffrischen', [OperatorModulesController::class, 'refresh'])->name('module.refresh');
            Route::post('zustand', [OperatorModulesController::class, 'activate'])->name('module.activate');
            Route::post('berechtigungen/{action}', [OperatorModulesController::class, 'access'])->whereIn('action', ['approve', 'confirm', 'reject'])->name('module.access');
        });

        Route::get('betreiberpersonen', [OperatorPeopleController::class, 'index'])->name('people');
        Route::post('betreiberpersonen', [OperatorPeopleController::class, 'store'])->name('people.store');
        Route::post('betreiberpersonen/{entry}/{action}', [OperatorPeopleController::class, 'act'])->whereUuid('entry')->whereIn('action', ['approve', 'reject', 'revoke'])->name('people.act');

        Route::get('plattformrollen', [OperatorPlatformController::class, 'index'])->name('platform');
        Route::post('plattformrollen', [OperatorPlatformController::class, 'store'])->name('platform.store');
        Route::post('plattformrollen/{assignment}/{action}', [OperatorPlatformController::class, 'act'])->whereUuid('assignment')
            ->whereIn('action', ['approve', 'reject', 'sight', 'review', 'suspend', 'resume', 'revoke'])->name('platform.act');
    });
});
