<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_profiles', function (Blueprint $table): void {
            $table->string('identity_full_name', 150)->nullable();
            $table->text('identity_cin_encrypted')->nullable();
            $table->string('identity_cin_last4', 12)->nullable();
            $table->string('identity_phone', 30)->nullable();
            $table->string('business_type', 40)->nullable();
            $table->string('company_name', 150)->nullable();
            $table->string('ice_number', 30)->nullable();
            $table->string('rc_number', 50)->nullable();
            $table->string('city', 100)->nullable();
            $table->text('business_address')->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('bank_account_holder', 150)->nullable();
            $table->text('rib_encrypted')->nullable();
            $table->string('rib_last4', 12)->nullable();
            $table->boolean('terms_accepted')->default(false);
            $table->string('terms_version', 40)->nullable();
            $table->string('terms_signed_name', 150)->nullable();
            $table->timestamp('terms_signed_at')->nullable();
            $table->string('terms_signature_hash', 64)->nullable();
            $table->string('terms_signed_ip', 45)->nullable();
        });

        Schema::create('seller_kyc_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seller_profile_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->string('document_type', 50);
            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->timestamps();
            $table->index(['seller_profile_id', 'document_type']);
        });

        Schema::create('seller_application_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seller_profile_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('action', 50);
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40);
            $table->text('comment')->nullable();
            $table->timestamps();
            $table->index(['seller_profile_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_application_events');
        Schema::dropIfExists('seller_kyc_documents');

        Schema::table('seller_profiles', function (Blueprint $table): void {
            $table->dropColumn([
                'identity_full_name',
                'identity_cin_encrypted',
                'identity_cin_last4',
                'identity_phone',
                'business_type',
                'company_name',
                'ice_number',
                'rc_number',
                'city',
                'business_address',
                'bank_name',
                'bank_account_holder',
                'rib_encrypted',
                'rib_last4',
                'terms_accepted',
                'terms_version',
                'terms_signed_name',
                'terms_signed_at',
                'terms_signature_hash',
                'terms_signed_ip',
            ]);
        });
    }
};
