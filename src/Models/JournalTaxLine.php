<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Exceptions\JournalImmutableException;
use ESolution\LaravelAccounting\Support\Tax\TaxIdentity;
use ESolution\LaravelAccounting\Support\Tax\TaxLineData;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * Tax detail of a journal line (acc_journal_tax_lines): PPN/PPnBM per faktur or nota retur, PPh per bukti potong,
 * PPh 25/29 per setoran. Written by JournalService::journalByMapping() from an item's `tax_lines` inside the
 * posting transaction; immutable once the journal is posted (like the journal lines).
 *
 * @property string $id
 * @property string $journal_entry_id
 * @property string|null $journal_entry_detail_id
 * @property string|null $tax_code_id
 * @property string $tax_code
 * @property string $tax_type
 * @property string $direction
 * @property string $dpp
 * @property string|null $dpp_nilai_lain
 * @property string|null $rate
 * @property string $amount
 * @property bool|null $ppn_creditable
 * @property string $masa
 * @property string|null $credit_masa
 * @property string|null $document_type
 * @property string|null $document_number
 * @property \Illuminate\Support\Carbon|null $document_date
 * @property string|null $kode_transaksi
 * @property string|null $reference_document_number
 * @property string|null $cancels_tax_line_id
 * @property string|null $counterparty_name
 * @property string|null $counterparty_id_type
 * @property string|null $counterparty_npwp
 * @property string|null $counterparty_nik
 * @property string|null $counterparty_nitku
 * @property string|null $counterparty_country
 * @property string|null $facility_code
 * @property string|null $coretax_object_code
 */
class JournalTaxLine extends TransactionDataModel
{
    public const DIRECTIONS = ['output', 'input'];

    /** Columns that may be filled once after posting (when still empty). */
    public const FILL_ONCE = ['document_number', 'document_date'];

    protected string $baseTable = 'journal_tax_lines';

    protected $fillable = [
        'journal_entry_id', 'journal_entry_detail_id', 'tax_code_id', 'tax_code', 'tax_type', 'direction', 'dpp',
        'dpp_nilai_lain', 'rate', 'amount', 'ppn_creditable', 'counterparty_name', 'counterparty_id_type',
        'counterparty_npwp', 'counterparty_nik', 'counterparty_nitku', 'counterparty_country', 'document_type',
        'document_number', 'document_date', 'reference_document_number', 'masa', 'credit_masa', 'facility_code',
        'kode_transaksi', 'coretax_object_code', 'cancels_tax_line_id',
    ];

    protected $casts = [
        'dpp' => 'decimal:2',
        'dpp_nilai_lain' => 'decimal:2',
        'rate' => 'decimal:4',
        'amount' => 'decimal:2',
        'ppn_creditable' => 'boolean',
        'document_date' => 'date',
    ];

    protected static function booted(): void
    {
        $guard = function (self $line) {
            foreach (array_unique(array_filter([$line->getOriginal('journal_entry_id'), $line->journal_entry_id])) as $headerId) {
                if (JournalEntry::query()->find($headerId)?->wasPostedOriginally()) {
                    throw new JournalImmutableException;
                }
            }
        };

        static::creating($guard);
        static::updating(function (self $line) use ($guard) {
            // Fill-once exception: DJP assigns the faktur NSFP / bupot number after posting; an empty document
            // number or date may be filled later (TaxPostingService::attachDocument), never changed.
            $dirty = array_diff(array_keys($line->getDirty()), ['updated_at']);
            $fillOnly = $dirty !== [] && array_diff($dirty, self::FILL_ONCE) === []
                && collect($dirty)->every(fn (string $field) => $line->getOriginal($field) === null);
            if (! $fillOnly) {
                $guard($line);
            }
            $line->validateDocument();
        });
        static::deleting($guard);
    }

    /**
     * Rechecks a changed document number/date (the fill-once path bypasses TaxLineData): number format per document
     * type, and the PPN credit window counted from the faktur date.
     */
    public function validateDocument(): void
    {
        $errors = [];
        if ($this->isDirty('document_number') && $this->document_number !== null
            && ($error = TaxIdentity::documentNumberError($this->document_type, $this->document_number, $this->document_type === 'faktur' ? $this->kode_transaksi : null))) {
            $errors['document_number'][] = $error;
        }
        if ($this->isDirty('document_date') && $this->document_date !== null && $this->credit_masa !== null
            && ($error = TaxLineData::creditWindowError($this->document_date->format('Y-m'), $this->credit_masa))) {
            $errors['document_date'][] = $error;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    /** @return BelongsTo<JournalEntryDetail, $this> */
    public function detail(): BelongsTo
    {
        return $this->belongsTo(JournalEntryDetail::class, 'journal_entry_detail_id');
    }

    /** @return BelongsTo<TaxCode, $this> */
    public function taxCode(): BelongsTo
    {
        return $this->belongsTo(TaxCode::class, 'tax_code_id');
    }
}
