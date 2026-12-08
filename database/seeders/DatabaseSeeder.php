<?php

namespace Database\Seeders;

use App\Support\Audit\AuditContext;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $audit = app(AuditContext::class);
        $audit->suspend();

        try {
            $this->call([
                LocationSeeder::class,
                UserSeeder::class,
                LookupSeeder::class,
                LeadSeeder::class,
                IntakeSeeder::class,
                SaleSeeder::class,
                TaskSeeder::class,
                ActionPlanSeeder::class,
                MilestoneSeeder::class,
            ]);
        } finally {
            $audit->resume();
        }

        $this->call(AuditLogSeeder::class);
    }
}
