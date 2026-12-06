<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_notifications', function (Blueprint $table): void {
            $table->id();
            $table->string('type', 24)->index();
            $table->string('node', 16)->index();
            $table->string('severity', 16);
            $table->string('title', 120);
            $table->string('message', 500);
            $table->string('fingerprint', 120)->unique();
            $table->timestamp('triggered_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_notifications');
    }
};
