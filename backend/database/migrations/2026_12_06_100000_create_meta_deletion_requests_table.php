<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_deletion_requests', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('subject_hash', 64)->index();
            $table->unsignedInteger('connections_cleared')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_deletion_requests');
    }
};
