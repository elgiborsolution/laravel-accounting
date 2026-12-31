<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\AccountingServiceCode;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Repositories\ServiceRepository;
use ESolution\LaravelAccounting\Support\ServiceCatalog;

class AccountingService
{
    public function __construct(
        protected ServiceCatalog $serviceCatalog,
        protected ServiceRepository $services
    ) {}

    public function journal()
    {
        return app(JournalService::class);
    }

    public function coa()
    {
        return app(CoaService::class);
    }

    public function mapping()
    {
        return app(MappingService::class);
    }

    public function closing()
    {
        return app(ClosingService::class);
    }

    public function report()
    {
        return app(ReportService::class);
    }

    /** Account roles (Pemetaan Akun): resolve, assign, missingRequired(). */
    public function roles(): AccountRoleService
    {
        return app(AccountRoleService::class);
    }

    /** SAK financial statements, Neraca Saldo, Buku Besar, Jurnal Umum. */
    public function statements(): StatementService
    {
        return app(StatementService::class);
    }

    /** Tax calculator: ppn(), withholding(), pph21Monthly/Daily/Annual(), corporateIncomeTax(), pph25Installment(). */
    public function tax(): TaxService
    {
        return app(TaxService::class);
    }

    /** Tax posting templates (sales/purchase with PPN, retur, PPN netting, withholding, payroll, PPh 25/29, deferred tax). */
    public function taxPosting(): TaxPostingService
    {
        return app(TaxPostingService::class);
    }

    /** Tax reports: Rekap PPN / PPh masa, bukti potong register, rekonsiliasi fiskal, tax calendar. */
    public function taxReports(): TaxReportService
    {
        return app(TaxReportService::class);
    }

    /** AR/AP open items (5.1): describe(), allocate(), release(), backfill(). */
    public function openItems(): Subledger\OpenItemService
    {
        return app(Subledger\OpenItemService::class);
    }

    /** Umur Piutang / Utang (aging) and Kartu Piutang / Utang (5.1). */
    public function subledger(): Subledger\SubledgerReportService
    {
        return app(Subledger\SubledgerReportService::class);
    }

    /** Rekonsiliasi bank (5.1): sessions, statement import, matching, adjustments, report, close. */
    public function bankReconciliation(): Subledger\BankReconciliationService
    {
        return app(Subledger\BankReconciliationService::class);
    }

    /** Fixed assets (5.1): register, depreciation run, disposal, Daftar Aset Tetap. */
    public function fixedAssets(): FixedAssetService
    {
        return app(FixedAssetService::class);
    }

    /** Budgets (Anggaran): create, lines, approve/lock, copy, CSV, Laporan Anggaran vs Realisasi (5.1). */
    public function budgets(): BudgetService
    {
        return app(BudgetService::class);
    }

    /** Exchange rates: rateFor($currency, $date, $source) (tax lines: 'kmk_pajak'), convert(), taxBase() (5.1). */
    public function exchangeRates(): ExchangeRateService
    {
        return app(ExchangeRateService::class);
    }

    /** FX differences: unrealised month-end revalue(), realised settlementLines() (5.1). */
    public function fx(): FxRevaluationService
    {
        return app(FxRevaluationService::class);
    }

    /**
     * Run $callback with $userKey as the acting user (posted_by, created_by, closed_by, audit user_id) instead of
     * auth()->id(): for queued and system jobs. Max 36 characters; nested calls restore the outer key (5.3).
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    public function actingAs(string|int $userKey, \Closure $callback): mixed
    {
        return \ESolution\LaravelAccounting\Support\ActingUser::run($userKey, $callback);
    }

    public function service(string|AccountingServiceCode $service): ?Service
    {
        return $this->services->findByCode($this->serviceCatalog->normalizeCode($service));
    }

    public function catalog(): ServiceCatalog
    {
        return $this->serviceCatalog;
    }
}
