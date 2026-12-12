<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An AI assistant connected by approval holds an ordinary API key that lasts an hour, renewed with a refresh token.
 * The assistant programs that asked to connect are remembered by name and return address; they hold no secret.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_clients', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 48)->unique();
            $table->string('name', 80);
            $table->json('redirect_uris');
            $table->timestamps();
        });

        Schema::table('api_keys', function (Blueprint $table) {
            $table->string('oauth_client_id', 48)->nullable();
            $table->char('refresh_hash', 64)->nullable()->unique();
            $table->timestamp('refresh_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('api_keys', function (Blueprint $table) {
            $table->dropColumn(['oauth_client_id', 'refresh_hash', 'refresh_expires_at']);
        });
        Schema::dropIfExists('oauth_clients');
    }
};
