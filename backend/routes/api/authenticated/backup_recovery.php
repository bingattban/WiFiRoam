<?php

declare(strict_types=1);

use App\Modules\Operations\Http\Controllers\BackupAndRecoveryController;
use Illuminate\Support\Facades\Route;

// Phase 24.5-24.8 (ADR-013): Backup & Recovery Administration + Google Drive OAuth
Route::get('/admin/backups/status', [BackupAndRecoveryController::class, 'status']);
Route::put('/admin/backups/policy', [BackupAndRecoveryController::class, 'updatePolicy']);
Route::post('/admin/backups/google-drive/oauth/initiate', [BackupAndRecoveryController::class, 'initiateGoogleDriveOAuth']);
Route::post('/admin/backups/google-drive/oauth/complete', [BackupAndRecoveryController::class, 'completeGoogleDriveOAuth']);
Route::post('/admin/backups/google-drive/disconnect', [BackupAndRecoveryController::class, 'disconnectGoogleDrive']);
Route::post('/admin/backups/google-drive/quota/refresh', [BackupAndRecoveryController::class, 'refreshGoogleDriveQuota']);
Route::post('/admin/backups/snapshots', [BackupAndRecoveryController::class, 'triggerBackup']);
Route::post('/admin/backups/binlogs/ship', [BackupAndRecoveryController::class, 'shipBinlog']);
Route::post('/admin/backups/snapshots/{snapshotId}/verify', [BackupAndRecoveryController::class, 'verifySnapshot'])
    ->whereNumber('snapshotId');
Route::post('/admin/backups/snapshots/{snapshotId}/recovery-drill', [BackupAndRecoveryController::class, 'runRecoveryDrill'])
    ->whereNumber('snapshotId');
