<?php

use App\Http\Controllers\PhotoUploadController;
use Illuminate\Support\Facades\Route;

/*
 * Photograph files, sent outside the session (work package 6; D-111).
 *
 * Loaded WITHOUT the `web` middleware group (bootstrap/app.php): no session
 * is started, so no session lock is taken or waited for, and no cookie or
 * form token is read. The upload ticket in the X-Upload-Ticket header,
 * issued by the studio inside her session, is the only authority
 * (App\Photos\Upload\UploadTickets). Rate-limited per network address.
 * Not under /studio: the studio group's middleware needs the session.
 */
Route::middleware('throttle:photo-uploads')->group(function () {
    Route::post('uploads/photos', [PhotoUploadController::class, 'store'])->name('photo-uploads.store');
    Route::get('uploads/photos', [PhotoUploadController::class, 'status'])->name('photo-uploads.status');
});
