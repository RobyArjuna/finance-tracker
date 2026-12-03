<?php

namespace Database\Seeders;

use App\Enums\TransactionType;
use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    public const CATEGORIES = [
        'income' => ['Gaji', 'Freelance', 'Bonus', 'Investasi', 'Hadiah', 'Lainnya'],
        'expense' => ['Makanan', 'Transportasi', 'Belanja', 'Tagihan', 'Hiburan', 'Kesehatan', 'Kebutuhan Rumah', 'Pendidikan', 'Lainnya'],
    ];

    /** Idempotent: safe to run on every deploy. */
    public function run(): void
    {
        foreach (self::CATEGORIES as $type => $names) {
            foreach ($names as $name) {
                Category::firstOrCreate(['type' => TransactionType::from($type), 'name' => $name]);
            }
        }
    }
}
