<?php

use App\Http\Controllers\SiteWebManifestController;
use Illuminate\Support\Facades\Route;

Route::get('/site.webmanifest', SiteWebManifestController::class)->name('site.webmanifest');
