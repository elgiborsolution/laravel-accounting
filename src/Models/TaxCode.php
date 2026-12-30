<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Exceptions\TaxCodeNotFoundException;
use ESolution\LaravelAccounting\Models\Concerns\Audited;
use Illuminate\Support\Carbon;

/**
 * Date-effective tax code (acc_tax_codes): one row per code version, valid from effective_from through
 * effective_to (null = open). A code that has tax lines is never edited; a new version is added instead.
 *
 * @property string $id
 * @property string $code
 * @property string $tax_type
 * @property string|null $scheme
 * @property string $name
 * @property string|null $rate
 * @property int|null $dpp_numerator
 * @property int|null $dpp_denominator
 * @property string $base_percent
 * @property string $no_npwp_multiplier
 * @property string|null $coretax_object_code
 * @property string|null $kode_transaksi
 * @property string|null $document_type
 * @property bool|null $ppn_creditable
 * @property bool $is_final
 * @property string|null $gl_role
 * @property string|null $gl_role_input
 * @property array|null $params
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property bool $is_active
 * @property string|null $source
 */
class TaxCode extends MasterDataModel
{
    use Audited;

    public const TYPES = ['ppn', 'ppnbm', 'pph21', 'pph22', 'pph23', 'pph4_2', 'pph15', 'pph26', 'pph25', 'pph_badan'];

    public const PPN_SCHEMES = ['umum', 'mewah_penuh', 'nilai_lain_khusus', 'besaran_tertentu', 'dibebaskan', 'tidak_dipungut', 'dtp'];

    public const PPH_SCHEMES = ['tarif', 'ter_bulanan', 'ter_harian', 'pasal17', 'bukan_pegawai', 'angsuran', 'badan'];

    protected string $baseTable = 'tax_codes';

    protected $fillable = [
        'code', 'tax_type', 'scheme', 'name', 'rate', 'dpp_numerator', 'dpp_denominator', 'base_percent',
        'no_npwp_multiplier', 'coretax_object_code', 'kode_transaksi', 'document_type', 'ppn_creditable', 'is_final',
        'gl_role', 'gl_role_input', 'params', 'effective_from', 'effective_to', 'is_active', 'source',
    ];

    protected $casts = [
        'rate' => 'decimal:4',
        'base_percent' => 'decimal:4',
        'no_npwp_multiplier' => 'decimal:4',
        'dpp_numerator' => 'integer',
        'dpp_denominator' => 'integer',
        'ppn_creditable' => 'boolean',
        'is_final' => 'boolean',
        'is_active' => 'boolean',
        'params' => 'array',
        'effective_from' => 'date',
        'effective_to' => 'date',
    ];

    /** The active version of $code in force on $date (default today). */
    public static function effective(string $code, mixed $date = null): self
    {
        $day = Carbon::parse($date ?? now())->toDateString();

        return static::query()
            ->where('code', $code)
            ->where('is_active', true)
            // whereDate: date casts store "Y-m-d H:i:s" on some drivers (SQLite).
            ->whereDate('effective_from', '<=', $day)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $day))
            ->orderByDesc('effective_from')
            ->first() ?? throw new TaxCodeNotFoundException($code, $day);
    }

    /** True once any journal tax line references this version (then it may only be superseded). */
    public function isUsed(): bool
    {
        return JournalTaxLine::query()->where('tax_code_id', $this->id)->exists();
    }
}
