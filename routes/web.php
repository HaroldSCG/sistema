<?php

use Illuminate\Support\Facades\Route;

// La raíz no muestra la página de bienvenida de Laravel (deja ver la
// versión): todo entra por el inicio de sesión del panel. Quien ya tiene
// sesión pasa de ahí a su página de inicio.
Route::redirect('/', '/login')->name('inicio');
Route::get('/login', fn () => redirect()->route('filament.admin.auth.login'))->name('login');

// Direcciones de las páginas de Analítica que ahora son pestañas de otra página.
Route::redirect('/admin/analitica/calidad', '/admin/analitica/asistencia?ver=faltantes');
Route::redirect('/admin/analitica/incidencias', '/admin/analitica/conducta?ver=incidencias');
Route::redirect('/admin/analitica/punteo', '/admin/analitica/conducta?ver=punteo');
Route::redirect('/admin/analitica/suspensiones', '/admin/analitica/conducta?ver=suspensiones');
Route::redirect('/admin/analitica/relacion', '/admin/analitica/patrones?ver=relacion');
Route::redirect('/admin/analitica/similitud', '/admin/analitica/patrones?ver=parecidos');
