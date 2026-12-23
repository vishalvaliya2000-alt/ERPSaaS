<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_document_shares')) {
            return;
        }

        if (! Schema::hasColumn('product_document_shares', 'public_id')) {
            Schema::table('product_document_shares', function (Blueprint $table): void {
                $table->string('public_id', 32)->nullable()->after('id');
            });
        }

        DB::table('product_document_shares')
            ->whereNull('public_id')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('product_document_shares')
                        ->where('id', $row->id)
                        ->update(['public_id' => bin2hex(random_bytes(16))]);
                }
            });

        $uniqueIndexName = 'product_document_shares_public_id_unique';
        $hasUnique = collect(Schema::getIndexes('product_document_shares'))
            ->contains(fn (array $idx): bool => ($idx['unique'] ?? false) === true && ($idx['columns'] ?? []) === ['public_id']);

        if (! $hasUnique) {
            Schema::table('product_document_shares', function (Blueprint $table) use ($uniqueIndexName): void {
                $table->unique('public_id', $uniqueIndexName);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('product_document_shares') || ! Schema::hasColumn('product_document_shares', 'public_id')) {
            return;
        }

        $indexes = collect(Schema::getIndexes('product_document_shares'))
            ->filter(fn (array $idx): bool => ($idx['columns'] ?? []) === ['public_id']);

        Schema::table('product_document_shares', function (Blueprint $table) use ($indexes): void {
            foreach ($indexes as $idx) {
                if ($idx['unique'] ?? false) {
                    $table->dropUnique($idx['name']);
                } else {
                    $table->dropIndex($idx['name']);
                }
            }
            $table->dropColumn('public_id');
        });
    }
};
