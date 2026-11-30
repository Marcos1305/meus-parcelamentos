<?php

use App\Http\Controllers\CardController;
use App\Http\Controllers\ExportForAiController;
use App\Http\Controllers\ExportHistoryController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\InvoiceImportController;
use App\Http\Controllers\PurchaseController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('cartoes', [CardController::class, 'index'])->name('cards.index');
    Route::get('cartoes/novo', [CardController::class, 'create'])->name('cards.create');
    Route::post('cartoes', [CardController::class, 'store'])->name('cards.store');
    Route::get('cartoes/{card}/editar', [CardController::class, 'edit'])->name('cards.edit')->can('update', 'card');
    Route::patch('cartoes/{card}', [CardController::class, 'update'])->name('cards.update')->can('update', 'card');
    Route::delete('cartoes/{card}', [CardController::class, 'destroy'])->name('cards.destroy')->can('delete', 'card');

    Route::get('lancamentos/novo', [PurchaseController::class, 'create'])->name('purchases.create');
    Route::post('lancamentos', [PurchaseController::class, 'store'])->name('purchases.store');
    Route::patch('lancamentos/{purchase}/observacao', [PurchaseController::class, 'updateNotes'])
        ->name('purchases.notes')
        ->can('update', 'purchase');
    Route::delete('lancamentos/{purchase}', [PurchaseController::class, 'destroy'])->name('purchases.destroy')->can('delete', 'purchase');

    Route::get('importar', [InvoiceImportController::class, 'create'])->name('invoice-imports.create');
    Route::post('importar', [InvoiceImportController::class, 'store'])->name('invoice-imports.store');
    Route::get('importar/revisao', [InvoiceImportController::class, 'review'])->name('invoice-imports.review');
    Route::post('importar/confirmar', [InvoiceImportController::class, 'confirm'])->name('invoice-imports.confirm');

    Route::get('historico', [HistoryController::class, 'index'])->name('history.index');
    Route::get('historico/exportar', ExportHistoryController::class)->name('history.export');

    Route::get('exportar-para-ia', ExportForAiController::class)->name('ai-export');
});
