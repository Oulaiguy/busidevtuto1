<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        $defaults = [
            'currency.reference' => 'XOF',
            'currency.accepted' => ['XOF', 'EUR', 'USD', 'CNY'],
            'pricing.rounding_step' => 25,
            'pricing.rounding_upward' => true,
        ];

        foreach ($defaults as $key => $value) {
            if (Setting::get($key) === null) {
                Setting::put($key, $value);
            }
        }
    }
}
