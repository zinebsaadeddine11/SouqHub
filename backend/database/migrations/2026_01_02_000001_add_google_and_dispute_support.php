<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('google_sub', 255)->nullable()->unique();
        });
        Schema::create('dispute_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dispute_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->text('body')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            $table->string('attachment_mime')->nullable();
            $table->timestamps();
        });
        Schema::table('seller_profiles', function (Blueprint $table): void {
            $table->text('return_address')->nullable();
        });
        Schema::table('returns', function (Blueprint $table): void {
            $table->text('sender_address')->nullable();
            $table->string('tracking_code')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('returns', function (Blueprint $table): void {
            $table->dropUnique(['tracking_code']);
            $table->dropColumn(['sender_address', 'tracking_code']);
        });
        Schema::table('seller_profiles', function (Blueprint $table): void {
            $table->dropColumn('return_address');
        });
        Schema::dropIfExists('dispute_messages');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['google_sub']);
            $table->dropColumn('google_sub');
        });
    }
};
