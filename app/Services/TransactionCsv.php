<?php

namespace App\Services;

use App\Models\User;

/** CSV export of a user's transactions (UTF-8 with BOM so Excel reads Indonesian text correctly). */
class TransactionCsv
{
    public const HEADER = ['id', 'tanggal', 'periode', 'jenis', 'kategori', 'rekening', 'jumlah', 'keterangan'];

    public function __construct(private readonly TransactionService $transactions) {}

    /**
     * @param  string|null  $month  Y-m, or null for every transaction
     * @return array{csv: string, rows: int}
     */
    public function build(User $user, ?string $month = null): array
    {
        $query = $this->transactions->query($user, $month === null ? [] : ['month' => $month])
            ->with('category', 'weeklyPeriod', 'account')
            ->reorder()->orderBy('transaction_date')->orderBy('id');

        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::HEADER, escape: '');

        $rows = 0;
        // shortcut: loads all rows in memory, fine for personal volumes; switch to chunking if it grows large.
        foreach ($query->get() as $tx) {
            fputcsv($out, array_map($this->safe(...), [
                $tx->id,
                $tx->transaction_date->toDateString(),
                $tx->weeklyPeriod->label(),
                $tx->type->value,
                $tx->category->name,
                $tx->account?->name,
                $tx->amount,
                $tx->description,
            ]), escape: '');
            $rows++;
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return ['csv' => $csv, 'rows' => $rows];
    }

    /** Neutralise spreadsheet formulas in user-typed text (CSV injection). */
    private function safe(mixed $value): mixed
    {
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
