<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Signature numérique" was, until now, just an uploaded image with no
     * way to prove it hadn't been swapped after the fact. sha256 of the
     * signature file at submission time, checked again against the
     * currently-stored file whenever a reviewer opens the submission (see
     * FieldSubmission::verifySignatureIntegrity()) — not a full PKI/
     * non-repudiation scheme, but enough to detect tampering with the
     * stored file after the agent signed.
     */
    public function up(): void
    {
        Schema::table('field_submissions', function (Blueprint $table) {
            $table->string('signature_hash')->nullable()->after('signature_url');
        });
    }

    public function down(): void
    {
        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropColumn('signature_hash');
        });
    }
};
