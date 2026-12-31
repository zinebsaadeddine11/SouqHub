<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table): void {
            $table->boolean('hidden')->default(false);
        });
        Schema::table('review_reports', function (Blueprint $table): void {
            $table->string('status')->default('open');
        });
    }

    public function down(): void
    {
        Schema::table('review_reports', function (Blueprint $table): void {
            $table->dropColumn('status');
        });
        Schema::table('reviews', function (Blueprint $table): void {
            $table->dropColumn('hidden');
        });
    }
};
