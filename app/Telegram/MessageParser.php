<?php

namespace App\Telegram;

use App\Enums\TransactionType;
use App\Models\Category;
use App\Services\TransactionService;
use App\Services\WeeklyPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Rule-based parser for Indonesian finance messages, e.g.
 * "Pengeluaran 25000 makan siang kategori makanan", "Pemasukan 6,5jt gaji",
 * "Berapa pengeluaran saya minggu ini?", "Berikan laporan WEEK 01".
 */
class MessageParser
{
    private const EXPENSE_WORDS = ['pengeluaran', 'keluar', 'bayar', 'beli', 'spend'];

    private const INCOME_WORDS = ['pemasukan', 'masuk', 'terima', 'dapat', 'income'];

    /** Extra words that point to a category (category names themselves always match). */
    private const SYNONYMS = [
        'expense' => [
            'Makanan' => ['makan', 'minum', 'kopi', 'sarapan', 'jajan', 'snack', 'nasi', 'bakso'],
            'Transportasi' => ['bensin', 'parkir', 'ojek', 'ojol', 'grab', 'gojek', 'tol', 'transport', 'taksi', 'kereta', 'bus'],
            'Belanja' => ['baju', 'sepatu', 'shopping'],
            'Tagihan' => ['listrik', 'pln', 'air', 'pdam', 'pulsa', 'internet', 'wifi', 'cicilan', 'token'],
            'Hiburan' => ['nonton', 'film', 'game', 'bioskop', 'liburan', 'netflix', 'spotify'],
            'Kesehatan' => ['obat', 'dokter', 'apotek', 'vitamin', 'rs'],
            'Kebutuhan Rumah' => ['sabun', 'galon', 'gas', 'deterjen', 'rumah'],
            'Pendidikan' => ['sekolah', 'kursus', 'buku', 'kuliah', 'les', 'spp'],
        ],
        'income' => [
            'Freelance' => ['proyek', 'project', 'job'],
            'Investasi' => ['dividen', 'saham', 'bunga', 'reksadana'],
            'Hadiah' => ['kado', 'angpao', 'thr'],
        ],
    ];

    private const MONTHS = [
        'januari' => 1, 'jan' => 1, 'februari' => 2, 'feb' => 2, 'maret' => 3, 'mar' => 3,
        'april' => 4, 'apr' => 4, 'mei' => 5, 'juni' => 6, 'jun' => 6, 'juli' => 7, 'jul' => 7,
        'agustus' => 8, 'agu' => 8, 'agt' => 8, 'ags' => 8, 'september' => 9, 'sep' => 9,
        'oktober' => 10, 'okt' => 10, 'november' => 11, 'nov' => 11, 'desember' => 12, 'des' => 12,
    ];

    public function __construct(private readonly WeeklyPeriodService $periods) {}

    /** @param  array<int, string>  $accounts  the user's accounts, id => name */
    public function parse(string $text, ?CarbonImmutable $today = null, array $accounts = []): ParsedMessage
    {
        $today ??= CarbonImmutable::today();
        $lower = mb_strtolower(trim($text));

        return $this->parseQuery($lower, $today) ?? $this->parseTransaction($lower, $today, $accounts);
    }

    /** Account only, e.g. a reply to "Dari/ke rekening mana?". @param  array<int, string>  $accounts */
    public function parseAccount(string $text, array $accounts): ?int
    {
        return $this->extractAccount(' '.mb_strtolower(trim($text)).' ', $accounts)[0];
    }

    /** Amount only, e.g. a reply to "Berapa nominalnya?". */
    public function parseAmount(string $text): ?int
    {
        [$amount, $invalid] = $this->extractAmount(mb_strtolower($text));

        return $invalid ? null : $amount;
    }

    /** Category only, e.g. a reply to "Kategorinya apa?". */
    public function parseCategory(string $text, ?TransactionType $type): ?int
    {
        return $this->matchCategory(' '.mb_strtolower(trim($text)).' ', $type)?->id;
    }

    private function parseQuery(string $t, CarbonImmutable $today): ?ParsedMessage
    {
        $isQuestion = preg_match('/\b(berapa|laporan|ringkasan|rekap|total|saldo)\b/u', $t) || str_ends_with($t, '?');
        if (! $isQuestion) {
            return null;
        }
        // A message with an amount is a transaction ("pengeluaran 50rb top up saldo"), not a question.
        [$amount, $invalid] = $this->extractAmount(' '.preg_replace('/\b(?:week|minggu\s+ke)[\s-]*-?\d{1,3}\b/u', ' ', $t).' ');
        if ($amount !== null || $invalid) {
            return null;
        }

        $q = new ParsedMessage('query');

        if (preg_match('/\b(?:week|minggu\s+ke)[\s-]*(-?\d{1,3})\b/u', $t, $m)) {
            $q->period = 'week';
            $q->week = (int) $m[1];
        } elseif (preg_match('/\bminggu\s+(lalu|kemarin)\b/u', $t)) {
            $q->period = 'week';
            $q->week = $this->periods->numberFor($today) - 1;
        } elseif (preg_match('/\bbulan\s+(lalu|kemarin)\b/u', $t)) {
            $q->period = 'month';
            $q->month = $today->subMonthNoOverflow()->format('Y-m');
        } elseif (preg_match('/\bbulan\b/u', $t)) {
            $q->period = 'month';
            $q->month = $today->format('Y-m');
        } elseif (preg_match('/\bhari\s+ini\b/u', $t)) {
            $q->period = 'today';
        } elseif (preg_match('/\bsaldo\b/u', $t)) {
            $q->period = 'balance';
        } else {
            $q->period = 'week';
            $q->week = $this->periods->numberFor($today);
        }

        return $q;
    }

    private function parseTransaction(string $t, CarbonImmutable $today, array $accounts): ParsedMessage
    {
        $p = new ParsedMessage('transaction');
        $rest = ' '.$t.' ';

        // First, so digits in an account name are never read as an amount or date.
        [$p->accountId, $rest] = $this->extractAccount($rest, $accounts);
        [$p->date, $rest] = $this->extractDate($rest, $today);
        [$p->amount, $p->amountInvalid, $rest] = $this->extractAmount($rest, withRest: true);

        foreach ([[TransactionType::Expense, self::EXPENSE_WORDS], [TransactionType::Income, self::INCOME_WORDS]] as [$type, $words]) {
            $pattern = '/\s('.implode('|', $words).')\s/u';
            if (preg_match($pattern, $rest)) {
                $p->type ??= $type;
                $rest = preg_replace($pattern, ' ', $rest);
            }
        }

        // Explicit "kategori X" wins over keyword matching.
        $category = null;
        if (preg_match('/\skategori\s+(.+?)\s*$/u', $rest, $m)) {
            $category = $this->matchCategory(' '.$m[1].' ', $p->type);
            $rest = str_replace($m[0], ' ', $rest);
        }
        $category ??= $this->matchCategory($rest, $p->type);

        if ($category !== null) {
            $p->categoryId = $category->id;
            $p->type ??= $category->type;
            // Drop the category's own name from the description; keep synonyms like "bensin".
            $rest = str_replace(' '.mb_strtolower($category->name).' ', ' ', $rest);
        }

        $description = trim(preg_replace('/\s+/u', ' ', preg_replace('/\s(untuk|buat|utk|sebesar|rp\.?)\s/u', ' ', $rest)));
        $p->description = $description !== '' ? mb_substr($description, 0, 255) : null;

        return $p;
    }

    /**
     * Finds an account name (longest first), with an optional "dari/ke/via/..." before it.
     *
     * @param  array<int, string>  $accounts
     * @return array{0: ?int, 1: string} account id, remaining text
     */
    private function extractAccount(string $t, array $accounts): array
    {
        uasort($accounts, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        foreach ($accounts as $id => $name) {
            $n = preg_quote(mb_strtolower($name), '/');
            $pattern = "/\s(?:(?:dari|ke|via|lewat|pakai|pake|rekening|rek)\s+)?{$n}(?=\s)/u";
            if (preg_match($pattern, $t)) {
                return [(int) $id, preg_replace($pattern, ' ', $t, 1)];
            }
        }

        return [null, $t];
    }

    /** @return array{0: ?int, 1: bool, 2?: string} amount, invalid flag, remaining text */
    private function extractAmount(string $t, bool $withRest = false): array
    {
        $pattern = '/(?<![\w.,\/-])(?:rp\.?\s*)?(\d{1,3}(?:[.,]\d{3})+|\d+(?:[.,]\d+)?)\s*(rb|ribu|k|jt|juta)?(?![\w.,\/-])/u';
        if (! preg_match($pattern, $t, $m)) {
            return $withRest ? [null, false, $t] : [null, false];
        }

        $amount = $this->toRupiah($m[1], $m[2] ?? '');
        $invalid = $amount === null || $amount < 1 || $amount > TransactionService::MAX_AMOUNT;
        $rest = preg_replace($pattern, ' ', $t, 1);

        return $withRest ? [$invalid ? null : $amount, $invalid, $rest] : [$invalid ? null : $amount, $invalid];
    }

    /** "25.000" → 25000, "6,5" + "jt" → 6500000, "25,5" (no suffix) → null. Integer arithmetic only. */
    private function toRupiah(string $number, string $suffix): ?int
    {
        $multiplier = match ($suffix) {
            'rb', 'ribu', 'k' => 1_000,
            'jt', 'juta' => 1_000_000,
            default => 1,
        };

        // Without a suffix "1.250.000" groups thousands; with one, the separator is a decimal ("1,250jt" = 1.25 juta).
        if ($multiplier === 1 && preg_match('/^\d{1,3}(?:[.,]\d{3})+$/', $number)) {
            $digits = preg_replace('/\D/', '', $number);

            return strlen($digits) > 15 ? null : (int) $digits;
        }

        $parts = preg_split('/[.,]/', $number);
        if (count($parts) > 2 || strlen($parts[0]) > 15 || strlen($parts[1] ?? '') > 6) {
            return null;
        }
        $whole = (int) $parts[0] * $multiplier;
        if (! isset($parts[1])) {
            return $whole;
        }

        $scale = 10 ** strlen($parts[1]);
        $fraction = (int) $parts[1] * $multiplier;

        return $fraction % $scale === 0 ? $whole + intdiv($fraction, $scale) : null; // must be whole rupiah
    }

    /** @return array{0: ?CarbonImmutable, 1: string} */
    private function extractDate(string $t, CarbonImmutable $today): array
    {
        $months = implode('|', array_keys(self::MONTHS));
        $rules = [
            '/\s(?:tgl|tanggal)?\s*(\d{4})-(\d{1,2})-(\d{1,2})\s/u' => fn ($m) => [$m[1], $m[2], $m[3]],
            '/\s(?:tgl|tanggal)?\s*(\d{1,2})\/(\d{1,2})(?:\/(\d{2,4}))?\s/u' => fn ($m) => [$m[3] ?? null, $m[2], $m[1]],
            "/\s(?:tgl|tanggal)?\s*(\d{1,2})\s+({$months})(?:\s+(\d{4}))?\s/u" => fn ($m) => [$m[3] ?? null, self::MONTHS[$m[2]], $m[1]],
        ];

        foreach ($rules as $pattern => $toParts) {
            if (preg_match($pattern, $t, $m)) {
                [$y, $mo, $d] = $toParts($m);
                $noYear = $y === null || $y === '';
                $y = $noYear ? $today->year : ((int) $y < 100 ? 2000 + (int) $y : (int) $y);
                if (checkdate((int) $mo, (int) $d, (int) $y)) {
                    $date = CarbonImmutable::create((int) $y, (int) $mo, (int) $d);
                    // "tgl 28/12" typed on 2 Jan means last December, not eleven months ahead.
                    if ($noYear && $date->gt($today->addMonths(3))) {
                        $date = $date->subYear();
                    }

                    return [$date, preg_replace($pattern, ' ', $t, 1)];
                }
            }
        }

        if (preg_match('/\s(\d{1,2})\s+hari\s+(?:lalu|yang\s+lalu)\s/u', $t, $m)) {
            return [$today->subDays((int) $m[1]), str_replace($m[0], ' ', $t)];
        }
        foreach (['kemarin lusa' => 2, 'kemarin' => 1, 'hari ini' => 0] as $word => $days) {
            if (str_contains($t, " {$word} ")) {
                return [$today->subDays($days), str_replace(" {$word} ", ' ', $t)];
            }
        }

        return [null, $t];
    }

    private function matchCategory(string $t, ?TransactionType $type): ?Category
    {
        /** @var Collection<int, Category> $categories */
        $categories = Category::where('is_active', true)
            ->when($type, fn ($q) => $q->where('type', $type))
            ->get();

        // Exact category names first (longest first, so "kebutuhan rumah" beats "rumah"), then synonyms.
        $byName = $categories->sortByDesc(fn (Category $c) => mb_strlen($c->name))
            ->filter(fn (Category $c) => str_contains($t, ' '.mb_strtolower($c->name).' '));
        // "Lainnya" exists for both types: only usable when the type is known.
        $byName = $byName->reject(fn (Category $c) => $type === null && $c->name === 'Lainnya');
        if ($byName->isNotEmpty()) {
            return $byName->first();
        }

        foreach ($categories as $category) {
            $words = self::SYNONYMS[$category->type->value][$category->name] ?? [];
            foreach ($words as $word) {
                if (str_contains($t, " {$word} ")) {
                    return $category;
                }
            }
        }

        return null;
    }
}
