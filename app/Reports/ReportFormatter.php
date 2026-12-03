<?php

namespace App\Reports;

use Carbon\CarbonImmutable;

/** Renders reports as Telegram HTML messages in Indonesian. */
class ReportFormatter
{
    public static function rupiah(int $amount): string
    {
        return ($amount < 0 ? '-' : '').'Rp '.number_format(abs($amount), 0, ',', '.');
    }

    public static function date(CarbonImmutable $date, string $format = 'j M Y'): string
    {
        return $date->locale('id')->translatedFormat($format);
    }

    public function format(Report $report): string
    {
        $c = $report->current;
        $title = $report->type === 'weekly' ? 'Laporan Mingguan' : 'Laporan Bulanan';

        $lines = [
            "<b>{$title} — ".e($c->label).'</b>',
            e($this->range($c)),
            '',
            '💰 Pemasukan: <b>'.self::rupiah($c->income).'</b>',
            '💸 Pengeluaran: <b>'.self::rupiah($c->expense).'</b>',
            '📊 Arus kas bersih: <b>'.self::rupiah($c->net()).'</b>',
        ];

        if ($c->count === 0) {
            $lines[] = '';
            $lines[] = 'Tidak ada transaksi pada periode ini.';
        }

        if ($c->expenseBreakdown !== []) {
            $lines[] = '';
            $lines[] = '<b>Rincian pengeluaran</b>';
            foreach ($c->expenseBreakdown as $row) {
                $lines[] = '• '.e($row['category']).': '.self::rupiah($row['amount']).' ('.$this->share($row['amount'], $c->expense).')';
            }

            $top = $c->topExpenseCategory();
            $lines[] = '';
            $lines[] = '🏷 Kategori terbesar: <b>'.e($top['category']).'</b> ('.self::rupiah($top['amount']).')';
        }

        if ($c->largestExpense !== null) {
            $tx = $c->largestExpense;
            $what = trim(($tx->description ? $tx->description.', ' : '').$tx->category->name);
            $lines[] = '🔝 Transaksi terbesar: <b>'.self::rupiah($tx->amount).'</b> — '.e($what).' ('.self::date($tx->transaction_date, 'j M').')';
        }

        $p = $report->previous;
        $lines[] = '';
        $lines[] = '<b>Dibanding '.e($p->label).'</b>';
        $lines[] = 'Pemasukan: '.$this->change($c->income, $p->income);
        $lines[] = 'Pengeluaran: '.$this->change($c->expense, $p->expense);
        $lines[] = 'Arus kas bersih: '.$this->change($c->net(), $p->net());

        return implode("\n", $lines);
    }

    private function range(PeriodSummary $s): string
    {
        return self::date($s->from).' – '.self::date($s->to);
    }

    /** Percent of total, rounded half up, using integer arithmetic. */
    private function share(int $part, int $total): string
    {
        return $total > 0 ? intdiv($part * 200 + $total, $total * 2).'%' : '0%';
    }

    private function change(int $current, int $previous): string
    {
        $diff = $current - $previous;
        if ($diff === 0) {
            return 'sama ('.self::rupiah($current).')';
        }

        $text = ($diff > 0 ? 'naik ' : 'turun ').self::rupiah(abs($diff));
        if ($previous > 0) {
            $text .= ' ('.($diff > 0 ? '+' : '-').intdiv(abs($diff) * 200 + $previous, $previous * 2).'%)';
        }

        return $text.' → '.self::rupiah($current);
    }
}
