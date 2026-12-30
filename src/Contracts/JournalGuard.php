<?php

namespace ESolution\LaravelAccounting\Contracts;

use ESolution\LaravelAccounting\Models\JournalEntry;

/**
 * App rule consulted by JournalService inside the database transaction, after the journal row is locked and
 * before it changes: post (every posting, including auto-post on create and the mirror journal of a reversal),
 * reverse (the original journal), update_draft and delete_draft. Throw to refuse: the transaction rolls back.
 * A JournalGuardException (or any AccountingException) renders as its status (409) with its message.
 * Year-end closing journals (ClosingService) are system journals and are not guarded.
 *
 * Register any number of guards with a container tag:
 * $this->app->tag([ReconciliationLockGuard::class], JournalGuard::TAG).
 */
interface JournalGuard
{
    public const TAG = 'accounting.journal_guards';

    public const POST = 'post';

    public const REVERSE = 'reverse';

    public const UPDATE_DRAFT = 'update_draft';

    public const DELETE_DRAFT = 'delete_draft';

    /**
     * @param  string  $action  one of the constants above
     * @param  array<string, mixed>  $context  reverse: reason, date; update_draft: data (the new input)
     */
    public function check(string $action, JournalEntry $journal, array $context = []): void;
}
