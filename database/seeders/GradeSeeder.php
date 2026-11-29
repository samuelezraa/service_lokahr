<?php

namespace Database\Seeders;

use App\Models\Grade;
use Illuminate\Database\Seeder;

class GradeSeeder extends Seeder
{
    public function run(): void
    {
        $grades = [
            [
                'code'      => 'LV001',
                'name'      => 'Staff / Junior',
                'level'     => 1,
                'is_active' => true,
            ],
            [
                'code'      => 'LV002',
                'name'      => 'Senior Staff',
                'level'     => 2,
                'is_active' => true,
            ],
            [
                'code'      => 'LV003',
                'name'      => 'Supervisor',
                'level'     => 3,
                'is_active' => true,
            ],
            [
                'code'      => 'LV004',
                'name'      => 'Manager',
                'level'     => 4,
                'is_active' => true,
            ],
            [
                'code'      => 'LV005',
                'name'      => 'General Manager',
                'level'     => 5,
                'is_active' => false,
            ],
        ];

        foreach ($grades as $grade) {
            Grade::updateOrCreate(
                ['code' => $grade['code']],
                $grade
            );
        }
    }
}