<?php

use App\Callers;
use Illuminate\Support\Facades\Route;

Route::get('/repo', [Callers::class, 'viaRepo']);
