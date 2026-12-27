<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An answer remembers which question it answered and which form asked it, so a form's quality can be read from the answers alone, even
 * after the field is renamed or the form is republished. Additive and nullable; nothing existing is rewritten and no earlier answer is
 * guessed (an old answer has no question snapshot and no version: it reads null, never a made-up one).
 *
 * question: the wording the source used at capture (the form question or the sheet header), up to 255 characters.
 * form_version_id: the frozen version of one of our forms that the customer saw (null for an ad platform's form or a typed answer).
 * form_ref: the form's own identifier where it came from (our form's uuid, or the platform's form id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_field_values', function (Blueprint $table) {
            $table->string('question', 255)->nullable();
            $table->foreignId('form_version_id')->nullable()->constrained('landing_form_versions')->nullOnDelete();
            $table->string('form_ref', 120)->nullable();
            $table->index(['tenant_id', 'form_ref'], 'cfv_tenant_form_ref_index');
        });
    }

    public function down(): void
    {
        Schema::table('custom_field_values', function (Blueprint $table) {
            $table->dropIndex('cfv_tenant_form_ref_index');
            $table->dropConstrainedForeignId('form_version_id');
            $table->dropColumn(['question', 'form_ref']);
        });
    }
};
