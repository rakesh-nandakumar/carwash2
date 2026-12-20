<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_session_days', function (Blueprint $table) {
            $table->id();
            $table->string('session_key', 64);
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('activity_date');
            // DATETIME avoids MySQL's implicit/default rules for multiple
            // non-null TIMESTAMP columns in the same table.
            $table->dateTime('first_activity');
            $table->dateTime('last_activity');
            $table->unsignedInteger('request_count')->default(1);
            $table->timestamps();
            $table->unique(['session_key', 'activity_date']);
            $table->index(['tenant_id', 'activity_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_session_days');
    }
};
