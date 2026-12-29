<?php

namespace ESolution\LaravelAccounting\Contracts;

use ESolution\LaravelAccounting\Models\JournalEntry;

/**
 * Asked before a journal is posted (manual, mapped, draft post, reversal; not year-end closing journals).
 * Bind your own implementation (e.g. a laravel-approval-flow bridge) in a service provider:
 * $this->app->bind(JournalApprovalGate::class, MyGate::class).
 *
 * false on create (journalManual / journalByMapping with posting on): the journal is kept as a draft.
 * false on JournalService::post() or reverse(): JournalApprovalPendingException (409).
 */
interface JournalApprovalGate
{
    public function allows(JournalEntry $journal): bool;
}
