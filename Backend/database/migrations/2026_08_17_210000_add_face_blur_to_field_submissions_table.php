<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module 4, point 4 (RGPD) — trace du floutage des visages appliqué aux
 * photos de preuve une fois le comptage validé (voir
 * App\Services\FaceBlurService).
 *
 * face_blur_status distingue explicitement trois situations qu'il serait
 * dangereux de confondre :
 *  - 'blurred'       : au moins un visage a été anonymisé, les fichiers sur
 *                      disque sont les versions floutées ;
 *  - 'no_faces'      : photos analysées, aucun visage à anonymiser ;
 *  - 'unavailable'   : aucun détecteur disponible — les photos sont
 *                      INTACTES, une action manuelle reste nécessaire ;
 *  - 'not_applicable': la soumission ne porte aucune image floutable.
 * NULL = le floutage n'a pas encore été tenté (soumission non validée).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_submissions', function (Blueprint $table) {
            $table->string('face_blur_status')->nullable()->after('photo_headcount_confidence');
            $table->unsignedSmallInteger('faces_blurred_count')->nullable()->after('face_blur_status');
            $table->timestamp('faces_blurred_at')->nullable()->after('faces_blurred_count');
        });
    }

    public function down(): void
    {
        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropColumn(['face_blur_status', 'faces_blurred_count', 'faces_blurred_at']);
        });
    }
};
