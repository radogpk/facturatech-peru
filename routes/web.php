<?php

use App\Http\Controllers\Billing\CreditNoteController;
use App\Http\Controllers\Billing\InvoiceController;
use App\Http\Controllers\Billing\ReceivableController;
use App\Http\Controllers\Catalog\CustomerController;
use App\Http\Controllers\Catalog\ItemController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Platform\PlatformController;
use App\Http\Controllers\Platform\SupportModeController;
use App\Http\Controllers\PublicDocumentController;
use App\Http\Controllers\Reports\SalesReportController;
use App\Http\Controllers\ServiceDesk\QuotationController;
use App\Http\Controllers\ServiceDesk\ServiceOrderController;
use App\Http\Controllers\Tenancy\ActivityController;
use App\Http\Controllers\Tenancy\CompanySettingsController;
use App\Http\Controllers\Tenancy\IntegrationSettingsController;
use App\Http\Controllers\Tenancy\TeamController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('welcome');
})->name('home');

Route::get('/up/db', function () {
    DB::select('select 1');

    return response()->json(['ok' => true]);
})->name('health.db');

// Public receipt links (shared by WhatsApp): limited per IP because PDFs are expensive to render.
Route::middleware('throttle:public-documents')->group(function () {
    Route::get('/p/{token}', [PublicDocumentController::class, 'showInvoice'])->name('public.invoices.show');
    Route::get('/p/{token}/pdf', [PublicDocumentController::class, 'downloadInvoicePdf'])->name('public.invoices.pdf');
    Route::get('/p/{token}/xml', [PublicDocumentController::class, 'downloadInvoiceXml'])->name('public.invoices.xml');
    Route::get('/p/{token}/cdr', [PublicDocumentController::class, 'downloadInvoiceCdr'])->name('public.invoices.cdr');
    Route::get('/q/{token}/pdf', [PublicDocumentController::class, 'downloadQuotationPdf'])->name('public.quotations.pdf');
});

Route::middleware(['auth'])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    Route::get('/settings/company', [CompanySettingsController::class, 'edit'])->name('settings.company.edit');
    Route::post('/settings/company', [CompanySettingsController::class, 'update'])->name('settings.company.update');

    Route::middleware(['company.assigned'])->group(function () {
        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('/customers/lookup', [CustomerController::class, 'lookup'])->name('customers.lookup');
        Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->whereNumber('customer')->name('customers.show');
        Route::patch('/customers/{customer}', [CustomerController::class, 'update'])->whereNumber('customer')->name('customers.update');

        Route::get('/items', [ItemController::class, 'index'])->name('items.index');
        Route::post('/items', [ItemController::class, 'store'])->name('items.store');
        Route::patch('/items/{item}', [ItemController::class, 'update'])->name('items.update');
        Route::patch('/items/{item}/toggle', [ItemController::class, 'toggle'])->name('items.toggle');

        Route::get('/service-orders', [ServiceOrderController::class, 'index'])->name('service-orders.index');
        Route::get('/service-orders/create', [ServiceOrderController::class, 'create'])->name('service-orders.create');
        Route::post('/service-orders', [ServiceOrderController::class, 'store'])->name('service-orders.store');
        Route::patch('/service-orders/{order}/status', [ServiceOrderController::class, 'updateStatus'])->name('service-orders.status');

        Route::get('/quotations', [QuotationController::class, 'index'])->name('quotations.index');
        Route::get('/quotations/create', [QuotationController::class, 'create'])->name('quotations.create');
        Route::post('/quotations', [QuotationController::class, 'store'])->name('quotations.store');
        Route::get('/quotations/{quotation}/convert', [QuotationController::class, 'convert'])->name('quotations.convert');

        Route::get('/reports/sales', [SalesReportController::class, 'show'])->name('reports.sales');
        Route::get('/reports/sales/export', [SalesReportController::class, 'export'])->name('reports.sales.export');

        Route::get('/settings/team', [TeamController::class, 'index'])->name('settings.team.index');
        Route::post('/settings/team', [TeamController::class, 'store'])->name('settings.team.store');
        Route::patch('/settings/team/{id}', [TeamController::class, 'update'])->whereNumber('id')->name('settings.team.update');
        Route::delete('/settings/team/{id}', [TeamController::class, 'destroy'])->whereNumber('id')->name('settings.team.destroy');

        Route::get('/settings/activity', [ActivityController::class, 'index'])->name('settings.activity');

        Route::get('/settings/integrations', [IntegrationSettingsController::class, 'edit'])->name('settings.integrations.edit');
        Route::post('/settings/integrations/tokens', [IntegrationSettingsController::class, 'storeToken'])->name('settings.integrations.tokens.store');
        Route::delete('/settings/integrations/tokens/{id}', [IntegrationSettingsController::class, 'revokeToken'])->whereNumber('id')->name('settings.integrations.tokens.revoke');
        Route::post('/settings/integrations/webhook', [IntegrationSettingsController::class, 'updateWebhook'])->name('settings.integrations.webhook');
    });

    Route::middleware(['company.configured'])->group(function () {
        Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/create', [InvoiceController::class, 'create'])->name('invoices.create');
        Route::post('/invoices', [InvoiceController::class, 'store'])->middleware('company.active')->name('invoices.store');
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/receivables', [ReceivableController::class, 'index'])->name('receivables.index');
        Route::post('/invoices/{invoice}/payments', [ReceivableController::class, 'store'])->name('invoices.payments.store');
        Route::delete('/invoices/{invoice}/payments/{paymentId}', [ReceivableController::class, 'destroy'])->whereNumber('paymentId')->name('invoices.payments.destroy');
        Route::post('/invoices/{invoice}/retry', [InvoiceController::class, 'retry'])->name('invoices.retry');
        Route::post('/invoices/{invoice}/credit-notes', [CreditNoteController::class, 'store'])->middleware('company.active')->name('invoices.credit-notes.store');
    });

    Route::post('/support/stop', [SupportModeController::class, 'stop'])->name('support.stop');

    Route::middleware(['platform.admin'])->prefix('platform')->group(function () {
        Route::get('/', [PlatformController::class, 'index'])->name('platform.index');
        Route::post('/companies/{id}/suspend', [PlatformController::class, 'suspend'])->whereNumber('id')->name('platform.companies.suspend');
        Route::post('/companies/{id}/reactivate', [PlatformController::class, 'reactivate'])->whereNumber('id')->name('platform.companies.reactivate');
        Route::post('/companies/{id}/quota', [PlatformController::class, 'updateQuota'])->whereNumber('id')->name('platform.companies.quota');
        Route::post('/companies/{id}/payments', [PlatformController::class, 'recordPayment'])->whereNumber('id')->name('platform.companies.payments.store');
        Route::delete('/companies/{id}/payments/{paymentId}', [PlatformController::class, 'deletePayment'])->whereNumber(['id', 'paymentId'])->name('platform.companies.payments.destroy');
        Route::post('/companies/{id}/support', [SupportModeController::class, 'start'])->whereNumber('id')->name('platform.companies.support');
        Route::post('/invitations', [PlatformController::class, 'inviteOwner'])->name('platform.invitations.store');
        Route::post('/invitations/{id}/resend', [PlatformController::class, 'resendInvite'])->whereNumber('id')->name('platform.invitations.resend');
        Route::delete('/invitations/{id}', [PlatformController::class, 'cancelInvite'])->whereNumber('id')->name('platform.invitations.destroy');
    });
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
