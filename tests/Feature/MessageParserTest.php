<?php

namespace Tests\Feature;

use App\Enums\TransactionType;
use App\Models\Category;
use App\Telegram\MessageParser;
use Carbon\CarbonImmutable;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MessageParserTest extends TestCase
{
    use RefreshDatabase;

    private MessageParser $parser;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        (new CategorySeeder)->run();
        $this->parser = app(MessageParser::class);
        $this->today = CarbonImmutable::parse('2026-12-03'); // Thursday, WEEK 01
    }

    private function cat(string $type, string $name): int
    {
        return Category::where(['type' => $type, 'name' => $name])->sole()->id;
    }

    public function test_account_is_extracted_and_removed_from_the_description(): void
    {
        $accounts = [1 => 'BCA', 2 => 'Mandiri', 3 => 'Shopee Pay', 4 => 'Shopee'];

        foreach ([
            'pengeluaran 25000 makan siang dari bca' => [1, 'makan siang'],
            'pemasukan 6500000 gaji ke mandiri' => [2, null],
            'pengeluaran 30000 kopi shopee pay' => [3, 'kopi'],
            'pengeluaran 30000 kopi via shopee' => [4, 'kopi'],
            'pengeluaran 30000 kopi' => [null, 'kopi'],
        ] as $text => [$id, $desc]) {
            $p = $this->parser->parse($text, $this->today, $accounts);
            $this->assertSame($id, $p->accountId, $text);
            $this->assertSame($desc, $p->description, $text);
        }
    }

    public static function transactions(): array
    {
        return [
            'spec example 1' => ['Pengeluaran 25000 makan siang kategori makanan', 'expense', 25000, ['expense', 'Makanan'], 'makan siang'],
            'spec example 2' => ['Pemasukan 6500000 gaji', 'income', 6500000, ['income', 'Gaji'], null],
            'spec example 3' => ['Pengeluaran 50000 bensin transportasi', 'expense', 50000, ['expense', 'Transportasi'], 'bensin'],
            'thousands dot' => ['pengeluaran 1.250.000 listrik', 'expense', 1250000, ['expense', 'Tagihan'], 'listrik'],
            'rb suffix' => ['keluar 25rb kopi', 'expense', 25000, ['expense', 'Makanan'], 'kopi'],
            'ribu word' => ['bayar parkir 5 ribu', 'expense', 5000, ['expense', 'Transportasi'], 'parkir'],
            'k suffix' => ['beli obat 75k', 'expense', 75000, ['expense', 'Kesehatan'], 'obat'],
            'decimal juta' => ['pemasukan 6,5jt gaji', 'income', 6500000, ['income', 'Gaji'], null],
            'decimal juta dot' => ['terima 1.5 juta freelance', 'income', 1500000, ['income', 'Freelance'], null],
            'rp prefix' => ['pengeluaran Rp 30.000 nonton', 'expense', 30000, ['expense', 'Hiburan'], 'nonton'],
            'type from category' => ['gaji 6500000', 'income', 6500000, ['income', 'Gaji'], null],
            'multi-word category' => ['pengeluaran 40000 galon kategori kebutuhan rumah', 'expense', 40000, ['expense', 'Kebutuhan Rumah'], 'galon'],
            'no category' => ['pengeluaran 10000 sesuatu', 'expense', 10000, null, 'sesuatu'],
            'lainnya needs type' => ['pemasukan 20000 lainnya', 'income', 20000, ['income', 'Lainnya'], null],
        ];
    }

    #[DataProvider('transactions')]
    public function test_transaction_messages(string $text, ?string $type, ?int $amount, ?array $category, ?string $description): void
    {
        $p = $this->parser->parse($text, $this->today);

        $this->assertSame('transaction', $p->intent);
        $this->assertSame($type, $p->type?->value);
        $this->assertSame($amount, $p->amount);
        $this->assertSame($category ? $this->cat(...$category) : null, $p->categoryId);
        $this->assertSame($description, $p->description);
        $this->assertFalse($p->amountInvalid);
    }

    public static function dates(): array
    {
        return [
            'default none' => ['pengeluaran 10000 makan', null],
            'kemarin' => ['pengeluaran 10000 makan kemarin', '2026-12-02'],
            'kemarin lusa' => ['pengeluaran 10000 makan kemarin lusa', '2026-12-01'],
            'n hari lalu' => ['pengeluaran 10000 makan 3 hari lalu', '2026-11-30'],
            'tgl d/m' => ['pengeluaran 10000 makan tgl 1/12', '2026-12-01'],
            'd/m/yyyy' => ['pengeluaran 10000 makan 29/11/2026', '2026-11-29'],
            'iso' => ['pengeluaran 10000 makan 2026-11-15', '2026-11-15'],
            'month name' => ['pengeluaran 10000 makan tanggal 28 november', '2026-11-28'],
            'short month + year' => ['pengeluaran 10000 makan 5 des 2025', '2025-12-05'],
        ];
    }

    #[DataProvider('dates')]
    public function test_dates_are_extracted_and_not_mistaken_for_amounts(string $text, ?string $date): void
    {
        $p = $this->parser->parse($text, $this->today);

        $this->assertSame($date, $p->date?->toDateString());
        $this->assertSame(10000, $p->amount);
        $this->assertSame('makan', $p->description);
    }

    public static function invalidAmounts(): array
    {
        return [
            ['pengeluaran 25000,5 makan'],
            ['pengeluaran 0 makan'],
            ['pengeluaran 99999999999999999 makan'],
            ['pengeluaran 1,0000000000000000000jt makan'], // unbounded fraction must not crash
        ];
    }

    public function test_suffix_makes_the_separator_a_decimal(): void
    {
        $this->assertSame(1250000, $this->parser->parse('pengeluaran 1,250jt makan', $this->today)->amount);
        $this->assertSame(1250000, $this->parser->parse('pengeluaran 1.250.000 makan', $this->today)->amount);
    }

    public function test_date_without_year_never_lands_months_in_the_future(): void
    {
        $jan2 = CarbonImmutable::parse('2027-01-02');

        $this->assertSame('2026-12-28', $this->parser->parse('pengeluaran 10000 makan tgl 28/12', $jan2)->date->toDateString());
        $this->assertSame('2026-12-28', $this->parser->parse('pengeluaran 10000 makan tgl 28/12', $this->today)->date->toDateString());
    }

    public function test_question_words_with_an_amount_are_a_transaction(): void
    {
        $p = $this->parser->parse('pengeluaran 50rb top up saldo', $this->today);

        $this->assertSame('transaction', $p->intent);
        $this->assertSame(50000, $p->amount);
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_amounts_are_flagged(string $text): void
    {
        $p = $this->parser->parse($text, $this->today);

        $this->assertTrue($p->amountInvalid);
        $this->assertNull($p->amount);
    }

    public function test_missing_amount_is_left_null(): void
    {
        $p = $this->parser->parse('pengeluaran makan siang', $this->today);

        $this->assertSame(TransactionType::Expense, $p->type);
        $this->assertNull($p->amount);
        $this->assertFalse($p->amountInvalid);
    }

    public function test_gibberish_is_an_empty_transaction(): void
    {
        $this->assertTrue($this->parser->parse('halo apa kabar', $this->today)->isEmptyTransaction());
    }

    public static function queries(): array
    {
        return [
            'spec this week' => ['Berapa pengeluaran saya minggu ini?', 'week', 1, null],
            'spec week 01' => ['Berikan laporan WEEK 01', 'week', 1, null],
            'minggu ke' => ['laporan minggu ke 3', 'week', 3, null],
            'last week' => ['berapa pengeluaran minggu lalu', 'week', 0, null],
            'this month' => ['total pengeluaran bulan ini', 'month', null, '2026-12'],
            'last month' => ['laporan bulan lalu', 'month', null, '2026-11'],
            'today' => ['berapa pengeluaran hari ini?', 'today', null, null],
            'balance' => ['berapa saldo saya', 'balance', null, null],
        ];
    }

    #[DataProvider('queries')]
    public function test_questions(string $text, string $period, ?int $week, ?string $month): void
    {
        $p = $this->parser->parse($text, $this->today);

        $this->assertSame('query', $p->intent);
        $this->assertSame($period, $p->period);
        $this->assertSame($week, $p->week);
        $this->assertSame($month, $p->month);
    }

    public function test_reply_helpers(): void
    {
        $this->assertSame(25000, $this->parser->parseAmount('25rb'));
        $this->assertNull($this->parser->parseAmount('dua puluh'));
        $this->assertSame($this->cat('expense', 'Makanan'), $this->parser->parseCategory('Makanan', TransactionType::Expense));
        $this->assertNull($this->parser->parseCategory('Gaji', TransactionType::Expense));
    }
}
