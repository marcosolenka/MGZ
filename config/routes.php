<?php

use App\Controllers\ApiController;
use App\Controllers\HomeController;
use Core\Router\Route;

// Web root (fallback)
Route::get('/', [HomeController::class, 'index'])->name('root');

// Health mínimo
Route::get('/api/health', [ApiController::class, 'health'])->name('api.health');

// Autenticação (RF12 / RNF04)
Route::post('/api/auth/login', [ApiController::class, 'login'])->name('api.auth.login');
Route::post('/api/auth/logout', [ApiController::class, 'logout'])->name('api.auth.logout');
Route::get('/api/auth/me', [ApiController::class, 'me'])->name('api.auth.me');

// Módulo Cliente — Totem & Busca (RF01-RF11, RF40)
Route::get('/api/catalog', [ApiController::class, 'catalog'])->name('api.catalog');
Route::get('/api/search', [ApiController::class, 'search'])->name('api.search');
Route::post('/api/orders', [ApiController::class, 'createOrder'])->name('api.orders.create');

// Módulo Caixa — Protegido: caixa, admin, root (RF23-RF27)
Route::get('/api/cashier/orders', [ApiController::class, 'cashierOrders'])->name('api.cashier.orders');
Route::post('/api/cashier/orders/{id}/confirm', [ApiController::class, 'cashierConfirmCash'])->name('api.cashier.confirm');
Route::post('/api/cashier/orders/{id}/cancel', [ApiController::class, 'cashierCancelCash'])->name('api.cashier.cancel');
Route::post('/api/cashier/orders/{id}/advance', [ApiController::class, 'cashierAdvanceOrder'])->name('api.cashier.advance');

// Módulo KDS — Tela da Cozinha (RF37-RF39)
Route::get('/api/kds', [ApiController::class, 'kds'])->name('api.kds');
Route::post('/api/kds/{id}/ready', [ApiController::class, 'kdsMarkReady'])->name('api.kds.ready');
Route::post('/api/kds/{id}/reopen', [ApiController::class, 'kdsReopen'])->name('api.kds.reopen');

// Módulo Painel de Senhas (RF28, RF29)
Route::get('/api/panel', [ApiController::class, 'panel'])->name('api.panel');

// Módulo Administrativo — Protegido: admin, root (RF15, RF20)
Route::get('/api/dashboard', [ApiController::class, 'dashboard'])->name('api.dashboard');
Route::get('/api/admin/products', [ApiController::class, 'adminProducts'])->name('api.admin.products');
Route::post('/api/admin/products/{id}/availability', [ApiController::class, 'adminToggleAvailability'])->name('api.admin.availability');

// Módulo Root — Protegido: root (RF30-RF35)
Route::get('/api/root/diagnostics', [ApiController::class, 'rootDiagnostics'])->name('api.root.diagnostics');
Route::post('/api/root/settings', [ApiController::class, 'rootUpdateSettings'])->name('api.root.settings');
