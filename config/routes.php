<?php

use App\Controllers\ApiController;
use App\Controllers\HomeController;
use Core\Router\Route;

// Web root (fallback)
Route::get('/', [HomeController::class, 'index'])->name('root');

// Health mínimo e identidade visual pública
Route::get('/api/health', [ApiController::class, 'health'])->name('api.health');
Route::get('/api/branding', [ApiController::class, 'branding'])->name('api.branding');

// Autenticação (RF12 / RNF04)
Route::post('/api/auth/login', [ApiController::class, 'login'])->name('api.auth.login');
Route::post('/api/auth/logout', [ApiController::class, 'logout'])->name('api.auth.logout');
Route::get('/api/auth/me', [ApiController::class, 'me'])->name('api.auth.me');
Route::put('/api/auth/profile', [ApiController::class, 'updateOwnProfile'])->name('api.auth.profile');

// Ativação / Pareamento de Terminais (RF41 / RNF04 / RN09)
Route::get('/api/terminals/status', [ApiController::class, 'terminalStatus'])->name('api.terminals.status');
Route::post('/api/terminals/activate', [ApiController::class, 'terminalActivate'])->name('api.terminals.activate');
Route::post('/api/terminals/deactivate', [ApiController::class, 'terminalDeactivate'])->name('api.terminals.deactivate');

// Módulo Cliente — Totem & Busca (RF01-RF11, RF40)
Route::get('/api/catalog', [ApiController::class, 'catalog'])->name('api.catalog');
Route::get('/api/search', [ApiController::class, 'search'])->name('api.search');
Route::post('/api/orders', [ApiController::class, 'createOrder'])->name('api.orders.create');

// Módulo Caixa — Protegido: caixa, admin, root (RF23-RF27)
Route::get('/api/cashier/orders', [ApiController::class, 'cashierOrders'])->name('api.cashier.orders');
Route::post('/api/cashier/orders/scan', [ApiController::class, 'cashierAdvanceByBarcode'])->name('api.cashier.scan');
Route::post('/api/cashier/orders/{id}/confirm', [ApiController::class, 'cashierConfirmCash'])->name('api.cashier.confirm');
Route::post('/api/cashier/orders/{id}/cancel', [ApiController::class, 'cashierCancelCash'])->name('api.cashier.cancel');
Route::post('/api/cashier/orders/{id}/advance', [ApiController::class, 'cashierAdvanceOrder'])->name('api.cashier.advance');
Route::post('/api/cashier/orders/{id}/recall', [ApiController::class, 'cashierRecallOrder'])->name('api.cashier.recall');
Route::post('/api/cashier/orders/{id}/reprint', [ApiController::class, 'cashierReprintOrder'])->name('api.cashier.reprint');

// Módulo KDS — Tela da Cozinha (RF37-RF39)
Route::get('/api/kds', [ApiController::class, 'kds'])->name('api.kds');
Route::post('/api/kds/{id}/ready', [ApiController::class, 'kdsMarkReady'])->name('api.kds.ready');
Route::post('/api/kds/{id}/reopen', [ApiController::class, 'kdsReopen'])->name('api.kds.reopen');

// Módulo Painel de Senhas (RF28, RF29)
Route::get('/api/panel', [ApiController::class, 'panel'])->name('api.panel');

// Módulo Administrativo — Protegido: admin, root (RF13-RF22)
Route::get('/api/dashboard', [ApiController::class, 'dashboard'])->name('api.dashboard');
Route::get('/api/dashboard/export', [ApiController::class, 'dashboardExport'])->name('api.dashboard.export');
Route::get('/api/admin/products', [ApiController::class, 'adminProducts'])->name('api.admin.products');
Route::post('/api/admin/products/upload-image', [ApiController::class, 'adminUploadProductImage'])->name('api.admin.products.upload');
Route::post('/api/admin/products', [ApiController::class, 'adminCreateProduct'])->name('api.admin.products.create');
Route::put('/api/admin/products/{id}', [ApiController::class, 'adminUpdateProduct'])->name('api.admin.products.update');
Route::post('/api/admin/products/{id}/availability', [ApiController::class, 'adminToggleAvailability'])->name('api.admin.availability');
Route::post('/api/admin/products/{id}/active', [ApiController::class, 'adminToggleActive'])->name('api.admin.active');
Route::delete('/api/admin/products/{id}', [ApiController::class, 'adminDeleteProduct'])->name('api.admin.products.delete');
Route::get('/api/admin/categories', [ApiController::class, 'adminCategories'])->name('api.admin.categories');
Route::post('/api/admin/categories/upload-image', [ApiController::class, 'adminUploadCategoryImage'])->name('api.admin.categories.upload');
Route::post('/api/admin/categories', [ApiController::class, 'adminCreateCategory'])->name('api.admin.categories.create');
Route::put('/api/admin/categories/{id}', [ApiController::class, 'adminUpdateCategory'])->name('api.admin.categories.update');
Route::post('/api/admin/categories/{id}/active', [ApiController::class, 'adminToggleCategoryActive'])->name('api.admin.categories.active');
Route::delete('/api/admin/categories/{id}', [ApiController::class, 'adminDeleteCategory'])->name('api.admin.categories.delete');
Route::get('/api/admin/flavors', [ApiController::class, 'adminFlavors'])->name('api.admin.flavors');
Route::post('/api/admin/flavors', [ApiController::class, 'adminCreateFlavor'])->name('api.admin.flavors.create');
Route::put('/api/admin/flavors/{id}', [ApiController::class, 'adminUpdateFlavor'])->name('api.admin.flavors.update');
Route::post('/api/admin/flavors/{id}/availability', [ApiController::class, 'adminToggleFlavorAvailability'])->name('api.admin.flavors.availability');
Route::post('/api/admin/flavors/{id}/active', [ApiController::class, 'adminToggleFlavorActive'])->name('api.admin.flavors.active');
Route::delete('/api/admin/flavors/{id}', [ApiController::class, 'adminDeleteFlavor'])->name('api.admin.flavors.delete');
Route::get('/api/admin/extras', [ApiController::class, 'adminExtras'])->name('api.admin.extras');
Route::post('/api/admin/extras', [ApiController::class, 'adminCreateExtra'])->name('api.admin.extras.create');
Route::put('/api/admin/extras/{id}', [ApiController::class, 'adminUpdateExtra'])->name('api.admin.extras.update');
Route::post('/api/admin/extras/{id}/availability', [ApiController::class, 'adminToggleExtraAvailability'])->name('api.admin.extras.availability');
Route::post('/api/admin/extras/{id}/active', [ApiController::class, 'adminToggleExtraActive'])->name('api.admin.extras.active');
Route::delete('/api/admin/extras/{id}', [ApiController::class, 'adminDeleteExtra'])->name('api.admin.extras.delete');
Route::get('/api/admin/users', [ApiController::class, 'adminUsers'])->name('api.admin.users');
Route::post('/api/admin/users', [ApiController::class, 'adminCreateUser'])->name('api.admin.users.create');
Route::put('/api/admin/users/{id}', [ApiController::class, 'adminUpdateUser'])->name('api.admin.users.update');
Route::post('/api/admin/users/{id}/active', [ApiController::class, 'adminToggleUserActive'])->name('api.admin.users.active');

// Módulo Root — Protegido: root (RF30-RF35)
Route::get('/api/root/diagnostics', [ApiController::class, 'rootDiagnostics'])->name('api.root.diagnostics');
Route::get('/api/root/logs', [ApiController::class, 'rootLogs'])->name('api.root.logs');
Route::post('/api/root/settings', [ApiController::class, 'rootUpdateSettings'])->name('api.root.settings');
Route::post('/api/root/upload-logo', [ApiController::class, 'rootUploadLogo'])->name('api.root.upload-logo');
Route::post('/api/root/upload-alert-audio', [ApiController::class, 'rootUploadAlertAudio'])->name('api.root.upload-alert-audio');
Route::post('/api/root/reset-alert-audio', [ApiController::class, 'rootResetAlertAudio'])->name('api.root.reset-alert-audio');
Route::post('/api/root/print-agents', [ApiController::class, 'rootCreatePrintAgent'])->name('api.root.print-agents.create');
Route::put('/api/root/print-agents/{id}', [ApiController::class, 'rootUpdatePrintAgent'])->name('api.root.print-agents.update');
Route::post('/api/root/print-agents/{id}/rotate-key', [ApiController::class, 'rootRotatePrintAgentKey'])->name('api.root.print-agents.rotate');
Route::post('/api/root/print-routing', [ApiController::class, 'rootUpdatePrintRouting'])->name('api.root.print-routing');
Route::post('/api/root/print-test', [ApiController::class, 'rootTestPrint'])->name('api.root.print-test');
Route::get('/api/root/terminals', [ApiController::class, 'rootTerminals'])->name('api.root.terminals');
Route::post('/api/root/terminals', [ApiController::class, 'rootCreateTerminal'])->name('api.root.terminals.create');
Route::put('/api/root/terminals/{id}', [ApiController::class, 'rootUpdateTerminal'])->name('api.root.terminals.update');
Route::post('/api/root/terminals/{id}/rotate-key', [ApiController::class, 'rootRotateTerminalKey'])->name('api.root.terminals.rotate');
Route::delete('/api/root/terminals/{id}', [ApiController::class, 'rootDeleteTerminal'])->name('api.root.terminals.delete');

// Agentes Locais de Impressão — Heartbeat autenticado por agentId + API Key (RF32 / RNF04)
Route::post('/api/print-agents/heartbeat', [ApiController::class, 'printAgentHeartbeat'])->name('api.print-agents.heartbeat');
