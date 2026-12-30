<?php

return [
    'sources' => [
        'bi_jisdor' => 'Bank Indonesia JISDOR rate',
        'bi_kurs_transaksi' => 'Bank Indonesia transaction rate (middle rate)',
        'kmk_pajak' => 'Tax rate (Minister of Finance decree, KMK)',
        'bank' => 'Bank rate',
        'manual' => 'Manual rate',
    ],
    'errors' => [
        'period_closed' => 'The revaluation journal of :date cannot be posted: :reason',
        'rate_missing' => 'No :source rate for :currencies on or before :date. Add the rate and retry.',
        'outdated' => 'Revaluation journal :journal is posted with other figures than the current balances and rates. Run again with redo to reverse and repost it.',
        'period_invalid' => 'The period must have the format YYYY-MM.',
        'source_invalid' => 'The rate source must be one of: :sources.',
        'positive' => ':field must be a number greater than 0.',
        'foreign_currency' => 'The currency must be a foreign ISO 4217 code (not the book currency).',
        'side' => 'side must be receivable or payable.',
        'account_required' => 'The account is required.',
        'duplicate' => 'A rate for this currency, source and date exists; edit that rate.',
    ],
    'revaluation' => [
        'description' => 'Unrealised foreign exchange revaluation :period (:source rate)',
        'line' => 'Revaluation :currency :foreign x :rate',
        'role_line' => 'Unrealised foreign exchange gain (loss)',
        'reversal_description' => 'Automatic reversal of foreign exchange revaluation :journal',
        'redo_reason' => 'Foreign exchange revaluation recalculated',
    ],
    'settlement' => [
        'line' => 'Realised foreign exchange gain (loss)',
    ],
    'responses' => [
        'listed' => 'Exchange rates retrieved successfully.',
        'shown' => 'Exchange rate retrieved successfully.',
        'created' => 'Exchange rate created successfully.',
        'updated' => 'Exchange rate updated successfully.',
        'deleted' => 'Exchange rate deleted successfully.',
        'revalued' => 'Foreign exchange revaluation finished.',
    ],
    'command' => [
        'residual' => 'Account :account_code (:currency_code): zero foreign balance but :booked left in the book currency. That is a realised difference (settled without settlementLines), not revalued; book it once to the laba_rugi_selisih_kurs_direalisasi role.',
        'none' => 'No foreign-currency balances to revalue.',
        'posted' => 'Entity :entity, :period: revaluation journal :journal and reversal :reversal posted (net difference :net).',
        'unchanged' => 'Entity :entity, :period: revaluation :journal is already posted with the same figures.',
        'nothing' => 'Entity :entity, :period: no exchange differences.',
        'dry_run' => 'Entity :entity, :period: dry run, net difference :net. Nothing posted.',
    ],
];
