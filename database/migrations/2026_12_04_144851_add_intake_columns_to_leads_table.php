<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('external_id')->nullable()->after('phone');
            $table->timestamp('assigned_at')->nullable()->after('location_id');
            $table->foreignId('intake_endpoint_id')->nullable()->after('assigned_at')->constrained()->nullOnDelete();
            $table->string('email_normalized')->nullable()->after('email');
            $table->string('phone_digits')->nullable()->after('phone');

            $table->unique(['intake_endpoint_id', 'external_id']);
            $table->index(['location_id', 'email_normalized']);
            $table->index(['location_id', 'phone_digits']);
        });

        DB::table('leads')
            ->select(['id', 'email', 'phone'])
            ->orderBy('id')
            ->chunkById(200, function ($leads): void {
                foreach ($leads as $lead) {
                    DB::table('leads')->where('id', $lead->id)->update([
                        'email_normalized' => $this->normalizeEmail($lead->email),
                        'phone_digits' => $this->normalizePhone($lead->phone),
                    ]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropUnique(['intake_endpoint_id', 'external_id']);
            $table->dropIndex(['location_id', 'email_normalized']);
            $table->dropIndex(['location_id', 'phone_digits']);
            $table->dropConstrainedForeignId('intake_endpoint_id');
            $table->dropColumn([
                'external_id',
                'assigned_at',
                'email_normalized',
                'phone_digits',
            ]);
        });
    }

    private function normalizeEmail(mixed $email): ?string
    {
        if (! is_string($email)) {
            return null;
        }

        $email = Str::lower(trim($email));

        return $email === '' ? null : $email;
    }

    private function normalizePhone(mixed $phone): ?string
    {
        if (! is_string($phone) && ! is_numeric($phone)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return $digits === '' ? null : $digits;
    }
};
