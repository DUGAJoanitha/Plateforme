<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multiple assignees per activity (the original TaskAssignee intent),
 * layered on top of the existing single Activity.responsible_id rather than
 * replacing it — responsible_id stays the primary owner for notifications
 * etc., this pivot is the broader assignee list shown/edited on the project
 * page's Objectifs & Activités tab.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->constrained('activities')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['activity_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_user');
    }
};
