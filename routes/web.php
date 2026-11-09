<?php

use App\Http\Controllers\Auth\ImisSsoController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\Auth\SessionHeartbeatController;
use App\Http\Controllers\AtonController;
use App\Http\Controllers\AtonSignatoryController;
use App\Http\Controllers\AtonSplitController;
use App\Http\Controllers\AtonUploadController;
use App\Http\Controllers\ComexExamineeController;
use App\Http\Controllers\ComexScheduleController;
use App\Http\Controllers\CopiController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EnlookupExamineeController;
use App\Http\Controllers\EnlookupScheduleController;
use App\Http\Controllers\GreenCardController;
use App\Http\Controllers\FeatureSettingController;
use App\Http\Controllers\HgeActivityController;
use App\Http\Controllers\HgeDashboardController;
use App\Http\Controllers\HgeDuplicatesController;
use App\Http\Controllers\HgeHelpController;
use App\Http\Controllers\HgeLookupController;
use App\Http\Controllers\HgeOcrKeywordController;
use App\Http\Controllers\HgeRecordsController;
use App\Http\Controllers\HgeRecycleController;
use App\Http\Controllers\HgeReviewController;
use App\Http\Controllers\HgeSchoolController;
use App\Http\Controllers\HgeToolsController;
use App\Http\Controllers\HgeUploadController;
use App\Http\Controllers\ModuleController;
use App\Http\Controllers\OnsaController;
use App\Http\Controllers\OsusAddressLookupController;
use App\Http\Controllers\OsusAnswerSheetValidatorController;
use App\Http\Controllers\OsusController;
use App\Http\Controllers\OsusDataEditorController;
use App\Http\Controllers\OsusDuplicateCheckerController;
use App\Http\Controllers\OsusExcelMergerController;
use App\Http\Controllers\OsusMiCheckerController;
use App\Http\Controllers\SpelsBackupController;
use App\Http\Controllers\SpelsEligibleController;
use App\Support\Modules;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware('guest')->group(function () {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::get('/sso', [ImisSsoController::class, 'show'])->middleware('throttle:30,1')->name('sso');
    Route::post('/sso', [ImisSsoController::class, 'store'])->middleware('throttle:30,1')->name('sso.store');
});

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');

    // Idle-timeout keep-alive; account-level like logout, so no module gate.
    Route::post('/session/heartbeat', SessionHeartbeatController::class)->middleware('throttle:30,1')->name('session.heartbeat');

    // Each module is open only to the roles whose sidebar lists it (Modules, gate
    // use-module); the middleware's argument is the Modules key.
    Route::prefix('enlookup')->name('enlookup.')->middleware('module:enlookup')->group(function () {
        Route::get('/', [EnlookupScheduleController::class, 'index'])->name('index');
        Route::post('/', [EnlookupScheduleController::class, 'store'])->name('store');
        Route::put('/{schedule}', [EnlookupScheduleController::class, 'update'])->name('update');
        Route::delete('/{schedule}', [EnlookupScheduleController::class, 'destroy'])->name('destroy');
        Route::get('/{schedule}/examinees', [EnlookupExamineeController::class, 'index'])->name('examinees');
        Route::post('/{schedule}/import', [EnlookupExamineeController::class, 'import'])->name('import');
    });

    Route::get('/onsa', [OnsaController::class, 'index'])->middleware('module:onsa.list')->name('onsa.index');
    Route::get('/onsa/import', [OnsaController::class, 'importPage'])->middleware('module:onsa.import')->name('onsa.import');
    Route::post('/onsa/import/{exam}', [OnsaController::class, 'import'])->middleware('module:onsa.import')->name('onsa.import.store');

    Route::prefix('osus')->name('osus.')->middleware('module:osus')->group(function () {
        Route::get('/', [OsusController::class, 'index'])->name('index');
        Route::post('/notices/acknowledge', [OsusController::class, 'acknowledge'])->name('acknowledge');
        Route::post('/tasks/{task}/request', [OsusController::class, 'requestAccess'])->name('request');
        Route::post('/tasks/{task}/take-over', [OsusController::class, 'takeOver'])->name('take-over');
        Route::post('/tasks/{task}/idle', [OsusController::class, 'markIdle'])->name('idle');
        Route::post('/requests/{osusRequest}/decide', [OsusController::class, 'decide'])->name('decide');
    });

    Route::prefix('osus/duplicate-checker')->name('osus.duplicate-checker.')->middleware('module:osus.duplicate_checker')->group(function () {
        Route::get('/', [OsusDuplicateCheckerController::class, 'index'])->name('index');
        Route::post('/', [OsusDuplicateCheckerController::class, 'store'])->name('store');
        Route::get('/{task}', [OsusDuplicateCheckerController::class, 'show'])->name('show');
        Route::put('/{task}/column', [OsusDuplicateCheckerController::class, 'scan'])->name('scan');
        Route::put('/{task}/cells', [OsusDuplicateCheckerController::class, 'save'])->name('save');
        Route::put('/{task}/label', [OsusDuplicateCheckerController::class, 'rename'])->name('rename');
        Route::get('/{task}/download', [OsusDuplicateCheckerController::class, 'download'])->name('download');
        Route::delete('/{task}', [OsusDuplicateCheckerController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('osus/excel-merger')->name('osus.excel-merger.')->middleware('module:osus.excel_merger')->group(function () {
        Route::get('/', [OsusExcelMergerController::class, 'index'])->name('index');
        Route::post('/', [OsusExcelMergerController::class, 'store'])->name('store');
        Route::get('/{task}', [OsusExcelMergerController::class, 'show'])->name('show');
        Route::post('/{task}/files', [OsusExcelMergerController::class, 'addFiles'])->name('files.add');
        Route::delete('/{task}/files/{uploadKey}', [OsusExcelMergerController::class, 'removeFile'])->name('files.remove');
        Route::put('/{task}/label', [OsusExcelMergerController::class, 'rename'])->name('rename');
        Route::get('/{task}/download', [OsusExcelMergerController::class, 'download'])->name('download');
        Route::delete('/{task}', [OsusExcelMergerController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('osus/data-editor')->name('osus.data-editor.')->middleware('module:osus.data_editor')->group(function () {
        Route::get('/', [OsusDataEditorController::class, 'index'])->name('index');
        Route::post('/', [OsusDataEditorController::class, 'store'])->name('store');
        Route::get('/{task}', [OsusDataEditorController::class, 'show'])->name('show');
        Route::get('/{task}/deleted', [OsusDataEditorController::class, 'deleted'])->name('deleted');
        Route::put('/{task}/cells', [OsusDataEditorController::class, 'save'])->name('save');
        Route::post('/{task}/rows/delete', [OsusDataEditorController::class, 'deleteRows'])->name('rows.delete');
        Route::post('/{task}/rows/restore', [OsusDataEditorController::class, 'restoreRows'])->name('rows.restore');
        Route::delete('/{task}/deleted', [OsusDataEditorController::class, 'clearDeleted'])->name('deleted.clear');
        Route::put('/{task}/label', [OsusDataEditorController::class, 'rename'])->name('rename');
        Route::get('/{task}/download', [OsusDataEditorController::class, 'download'])->name('download');
        Route::get('/{task}/download-deleted', [OsusDataEditorController::class, 'downloadDeleted'])->name('download-deleted');
        Route::delete('/{task}', [OsusDataEditorController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('osus/mi-checker')->name('osus.mi-checker.')->middleware('module:osus.mi_checker')->group(function () {
        Route::get('/', [OsusMiCheckerController::class, 'index'])->name('index');
        Route::post('/', [OsusMiCheckerController::class, 'store'])->name('store');
        Route::get('/{task}', [OsusMiCheckerController::class, 'show'])->name('show');
        Route::put('/{task}/cells', [OsusMiCheckerController::class, 'save'])->name('save');
        Route::put('/{task}/label', [OsusMiCheckerController::class, 'rename'])->name('rename');
        Route::get('/{task}/download', [OsusMiCheckerController::class, 'download'])->name('download');
        Route::delete('/{task}', [OsusMiCheckerController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('osus/address-lookup')->name('osus.address-lookup.')->middleware('module:osus.address_lookup')->group(function () {
        Route::get('/', [OsusAddressLookupController::class, 'index'])->name('index');
        Route::post('/', [OsusAddressLookupController::class, 'store'])->name('store');
        Route::get('/{task}', [OsusAddressLookupController::class, 'show'])->name('show');
        Route::put('/{task}/columns', [OsusAddressLookupController::class, 'updateColumns'])->name('columns');
        Route::put('/{task}/label', [OsusAddressLookupController::class, 'rename'])->name('rename');
        Route::get('/{task}/download', [OsusAddressLookupController::class, 'download'])->name('download');
        Route::delete('/{task}', [OsusAddressLookupController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('osus/answer-sheet-validator')->name('osus.answer-sheet-validator.')->middleware('module:osus.answer_sheet_validator')->group(function () {
        Route::get('/', [OsusAnswerSheetValidatorController::class, 'index'])->name('index');
        Route::post('/', [OsusAnswerSheetValidatorController::class, 'store'])->name('store');
        Route::get('/{task}', [OsusAnswerSheetValidatorController::class, 'show'])->name('show');
        Route::put('/{task}/settings', [OsusAnswerSheetValidatorController::class, 'settings'])->name('settings');
        Route::put('/{task}/edits', [OsusAnswerSheetValidatorController::class, 'saveEdits'])->name('edits');
        Route::put('/{task}/label', [OsusAnswerSheetValidatorController::class, 'rename'])->name('rename');
        Route::get('/{task}/download/{kind}', [OsusAnswerSheetValidatorController::class, 'download'])->name('download');
        Route::delete('/{task}', [OsusAnswerSheetValidatorController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('aton')->name('aton.')->group(function () {
        Route::get('/', [AtonController::class, 'index'])->middleware('module:aton.home')->name('home');
        Route::get('/activity', [AtonController::class, 'activity'])->middleware('module:aton.activity')->name('activity');

        Route::middleware('module:aton.files')->group(function () {
            Route::get('/files', [AtonUploadController::class, 'index'])->name('files');
            Route::post('/files', [AtonUploadController::class, 'store'])->name('files.store');
            Route::post('/files/{upload}/resplit', [AtonUploadController::class, 'resplit'])->name('files.resplit');
            Route::get('/files/{upload}/download', [AtonUploadController::class, 'download'])->name('files.download');
            Route::get('/files/{upload}/original', [AtonUploadController::class, 'original'])->name('files.original');
            Route::delete('/files/{upload}', [AtonUploadController::class, 'destroy'])->name('files.destroy');
        });

        Route::middleware('module:aton.home')->group(function () {
            Route::get('/splits/{split}/file', [AtonSplitController::class, 'file'])->name('splits.file');
            Route::get('/splits/{split}/signed', [AtonSplitController::class, 'signed'])->name('splits.signed');
            Route::put('/splits/{split}/rename', [AtonSplitController::class, 'rename'])->name('splits.rename');
            Route::post('/splits/{split}/sign', [AtonSplitController::class, 'sign'])->name('splits.sign');
            Route::delete('/splits/{split}/sign', [AtonSplitController::class, 'unsign'])->name('splits.unsign');
            Route::post('/splits/{split}/printed', [AtonSplitController::class, 'printed'])->name('splits.printed');

            Route::post('/signatories', [AtonSignatoryController::class, 'store'])->name('signatories.store');
            Route::put('/signatories/{signatory}', [AtonSignatoryController::class, 'update'])->name('signatories.update');
            Route::delete('/signatories/{signatory}', [AtonSignatoryController::class, 'destroy'])->name('signatories.destroy');
        });
    });

    Route::prefix('copi')->name('copi.')->middleware('module:copi')->group(function () {
        Route::get('/', [CopiController::class, 'index'])->name('index');
        Route::post('/', [CopiController::class, 'store'])->name('store');
        Route::put('/{record}', [CopiController::class, 'update'])->name('update');
        Route::delete('/{record}', [CopiController::class, 'destroy'])->name('destroy');
        Route::get('/{record}/file', [CopiController::class, 'file'])->name('file');
    });
    Route::prefix('comex')->name('comex.')->middleware('module:comex.schedules')->group(function () {
        Route::get('/schedules', [ComexScheduleController::class, 'index'])->name('schedules');
        Route::post('/schedules', [ComexScheduleController::class, 'store'])->name('schedules.store');
        Route::put('/schedules/{schedule}', [ComexScheduleController::class, 'update'])->name('schedules.update');
        Route::patch('/schedules/{schedule}/publish', [ComexScheduleController::class, 'publish'])->name('schedules.publish');
        Route::delete('/schedules/{schedule}', [ComexScheduleController::class, 'destroy'])->name('schedules.destroy');
        Route::get('/report', [ComexScheduleController::class, 'report'])->name('report');

        Route::get('/schedules/{schedule}/examinees', [ComexExamineeController::class, 'index'])->name('examinees');
        Route::post('/schedules/{schedule}/examinees', [ComexExamineeController::class, 'store'])->name('examinees.store');
        Route::post('/schedules/{schedule}/move', [ComexExamineeController::class, 'move'])->name('examinees.move');
        Route::delete('/schedules/{schedule}/unpaid', [ComexExamineeController::class, 'purge'])->name('examinees.purge');
        Route::get('/schedules/{schedule}/export', [ComexExamineeController::class, 'export'])->name('examinees.export');
        Route::put('/examinees/{examinee}', [ComexExamineeController::class, 'update'])->name('examinees.update');
        Route::delete('/examinees/{examinee}', [ComexExamineeController::class, 'destroy'])->name('examinees.destroy');
        Route::post('/examinees/{examinee}/receipt', [ComexExamineeController::class, 'receipt'])->name('examinees.receipt');
    });
    Route::get('/spels-database', [SpelsEligibleController::class, 'index'])->middleware('module:spels.list')->name('spels.index');
    Route::get('/spels-database/import', [SpelsEligibleController::class, 'importPage'])->middleware('module:spels.import')->name('spels.import');
    Route::post('/spels-database/import/{eligibility}', [SpelsEligibleController::class, 'import'])->middleware('module:spels.import')->name('spels.import.store');
    Route::delete('/spels-database/import/{eligibility}', [SpelsEligibleController::class, 'destroyAll'])->middleware('module:spels.import')->name('spels.destroy');
    Route::get('/spels-database/backup', [SpelsBackupController::class, 'index'])->middleware('module:spels.backup')->name('spels.backup');
    Route::post('/spels-database/backup', [SpelsBackupController::class, 'store'])->middleware('module:spels.backup')->name('spels.backup.store');
    Route::get('/spels-database/backup/{name}', [SpelsBackupController::class, 'download'])->middleware('module:spels.backup')->name('spels.backup.download');
    Route::delete('/spels-database/backup/{name}', [SpelsBackupController::class, 'destroy'])->middleware('module:spels.backup')->name('spels.backup.destroy');
    Route::get('/greencard', [GreenCardController::class, 'index'])->middleware('module:greencard')->name('greencard.index');
    Route::get('/greencard/file', [GreenCardController::class, 'show'])->middleware('module:greencard')->name('greencard.file');

    Route::prefix('settings/features')->name('settings.features.')->middleware('module:settings.features')->group(function () {
        Route::get('/', [FeatureSettingController::class, 'index'])->name('index');
        Route::patch('/{feature}', [FeatureSettingController::class, 'update'])->name('update');
    });

    Route::prefix('hge')->name('hge.')->group(function () {
        Route::get('/dashboard', [HgeDashboardController::class, 'index'])->middleware('module:hge.dashboard')->name('dashboard');
        Route::get('/dashboard/year', [HgeDashboardController::class, 'year'])->middleware('module:hge.dashboard')->name('dashboard.year');
        Route::get('/dashboard/report', [HgeDashboardController::class, 'download'])->middleware('module:hge.dashboard')->name('dashboard.report');
        Route::get('/help', [HgeHelpController::class, 'index'])->middleware('module:hge.help')->name('help');

        Route::get('/lookup', [HgeLookupController::class, 'index'])->middleware('module:hge.lookup')->name('lookup');
        Route::get('/lookup/column-values', [HgeLookupController::class, 'columnValues'])->middleware('module:hge.lookup')->name('lookup.values');
        Route::put('/lookup/{graduate}', [HgeLookupController::class, 'update'])->middleware('module:hge.lookup')->name('lookup.update');
        Route::delete('/lookup/{graduate}', [HgeLookupController::class, 'destroy'])->middleware('module:hge.lookup')->name('lookup.destroy');

        Route::get('/lookup/school-years', [HgeLookupController::class, 'schoolYears'])->middleware('module:hge.lookup')->name('lookup.school-years');
        Route::post('/lookup/bulk-date', [HgeLookupController::class, 'bulkDate'])->middleware('module:hge.lookup')->name('lookup.bulk-date');

        // The HGE application of a graduate: filed by anyone, approved by an administrator, reverted a step at a time.
        Route::post('/lookup/{graduate}/application', [HgeLookupController::class, 'file'])->middleware('module:hge.lookup')->name('lookup.file');
        Route::patch('/lookup/{graduate}/application', [HgeLookupController::class, 'approve'])->middleware('module:hge.lookup')->name('lookup.approve');
        Route::delete('/lookup/{graduate}/application', [HgeLookupController::class, 'revert'])->middleware('module:hge.lookup')->name('lookup.revert');

        Route::middleware('module:hge.upload')->group(function () {
            Route::get('/upload', [HgeUploadController::class, 'index'])->name('upload');
            Route::post('/upload', [HgeUploadController::class, 'store'])->middleware('throttle:30,1')->name('upload.store');
            Route::get('/upload/template', [HgeUploadController::class, 'downloadTemplate'])->name('upload.template');
            Route::post('/upload/template', [HgeUploadController::class, 'storeTemplate'])->middleware('throttle:30,1')->name('upload.template.store');
            Route::post('/uploads/{upload}/extract', [HgeUploadController::class, 'extract'])->middleware('throttle:30,1')->name('uploads.extract');
            Route::get('/uploads/{upload}/progress', [HgeUploadController::class, 'progress'])->name('uploads.progress');
            Route::post('/uploads/{upload}/reread', [HgeUploadController::class, 'reread'])->middleware('throttle:30,1')->name('uploads.reread');
            Route::post('/uploads/{upload}/campus', [HgeUploadController::class, 'changeCampus'])->name('uploads.campus');
            Route::post('/uploads/{upload}/transfer', [HgeUploadController::class, 'transfer'])->name('uploads.transfer');

            // Review of the extracted rows, then saving them as the records.
            Route::get('/review/template', [HgeReviewController::class, 'importTemplate'])->name('review.template');
            Route::get('/review/{upload}', [HgeReviewController::class, 'show'])->name('review');
            Route::put('/review/{upload}/draft', [HgeReviewController::class, 'saveDraft'])->name('review.draft');
            Route::post('/review/{upload}/duplicates', [HgeReviewController::class, 'duplicates'])->name('review.duplicates');
            Route::post('/review/{upload}/confirm-duplicates', [HgeReviewController::class, 'confirmDuplicates'])->name('review.confirm-duplicates');
            Route::post('/review/{upload}/save', [HgeReviewController::class, 'save'])->name('review.save');
            Route::post('/review/{upload}/import', [HgeReviewController::class, 'import'])->middleware('throttle:30,1')->name('review.import');
        });

        Route::middleware('module:hge.records')->group(function () {
            Route::get('/school-records', [HgeRecordsController::class, 'index'])->name('records');
            Route::get('/school-records/column-values', [HgeRecordsController::class, 'columnValues'])->name('records.values');
            Route::get('/school-records/report', [HgeRecordsController::class, 'report'])->name('records.report');
            Route::get('/uploads/{upload}', [HgeRecordsController::class, 'show'])->name('uploads.show');
            Route::get('/uploads/{upload}/file', [HgeRecordsController::class, 'file'])->name('uploads.file');
            Route::delete('/uploads/{upload}', [HgeRecordsController::class, 'destroy'])->name('uploads.destroy');
        });

        // The details of the duplicates an administrator confirmed against a saved record.
        Route::get('/lookup/{graduate}/duplicates', [HgeLookupController::class, 'duplicates'])->middleware('module:hge.lookup')->name('lookup.duplicates');

        Route::prefix('schools')->name('schools.')->middleware('module:hge.schools')->group(function () {
            Route::get('/', [HgeSchoolController::class, 'index'])->name('index');
            Route::post('/', [HgeSchoolController::class, 'store'])->name('store');
            Route::put('/{school}', [HgeSchoolController::class, 'update'])->name('update');
            Route::patch('/{school}/status', [HgeSchoolController::class, 'status'])->name('status');
            Route::delete('/{school}', [HgeSchoolController::class, 'destroy'])->name('destroy');
        });

        Route::get('/duplicates', [HgeDuplicatesController::class, 'index'])->middleware('module:hge.duplicates')->name('duplicates');
        Route::delete('/duplicates', [HgeDuplicatesController::class, 'destroy'])->middleware('module:hge.duplicates')->name('duplicates.destroy');

        Route::prefix('recycle-bin')->name('recycle.')->middleware('module:hge.recycle')->group(function () {
            Route::get('/', [HgeRecycleController::class, 'index'])->name('index');
            Route::post('/restore', [HgeRecycleController::class, 'restore'])->name('restore');
            Route::delete('/', [HgeRecycleController::class, 'purge'])->name('purge');
        });

        Route::get('/activity-log', [HgeActivityController::class, 'index'])->middleware('module:hge.activity')->name('activity');

        Route::prefix('tools')->name('tools.')->middleware('module:hge.tools')->group(function () {
            Route::get('/', [HgeToolsController::class, 'index'])->name('index');

            // Bulk filing of applications: upload, preview, confirm; then work the needs-review list.
            Route::post('/bulk/preview', [HgeToolsController::class, 'bulkPreview'])->middleware('throttle:20,1')->name('bulk.preview');
            Route::post('/bulk/apply', [HgeToolsController::class, 'bulkApply'])->middleware('throttle:20,1')->name('bulk.apply');
            Route::get('/bulk/report', [HgeToolsController::class, 'bulkReport'])->name('bulk.report');
            Route::get('/bulk/template', [HgeToolsController::class, 'bulkTemplate'])->name('bulk.template');
            Route::get('/bulk/review', [HgeToolsController::class, 'reviewItems'])->name('bulk.review');
            Route::post('/bulk/review/{item}', [HgeToolsController::class, 'resolveItem'])->whereNumber('item')->name('bulk.review.resolve');

            Route::post('/backups', [HgeToolsController::class, 'backupStore'])->name('backups.store');
            Route::get('/backups/{name}', [HgeToolsController::class, 'backupDownload'])->name('backups.download');
            Route::delete('/backups/{name}', [HgeToolsController::class, 'backupDestroy'])->name('backups.destroy');
        });

        Route::prefix('ocr-keywords')->name('keywords.')->middleware('module:hge.keywords')->group(function () {
            Route::get('/', [HgeOcrKeywordController::class, 'index'])->name('index');
            Route::post('/', [HgeOcrKeywordController::class, 'store'])->name('store');
            Route::delete('/{keyword}', [HgeOcrKeywordController::class, 'destroy'])->name('destroy');
        });
    });

    // Pages not ported yet; each is open only to the roles whose sidebar lists it.
    foreach (Modules::pages() as $key => $page) {
        if (isset($page['path']) && $key !== 'dashboard' && ! in_array($key, Modules::PORTED, true)) {
            Route::get($page['path'], ModuleController::class)
                ->defaults('module', $key)
                ->middleware("module:{$key}")
                ->name("modules.{$key}");
        }
    }
});
