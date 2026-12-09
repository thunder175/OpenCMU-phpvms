<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opencmu_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('pilot_id');
            $table->uuid('request_id');
            $table->unsignedBigInteger('bid_id');
            $table->string('flight_id', 40);
            $table->unsignedBigInteger('aircraft_id');
            $table->string('flight_ident');
            $table->string('departure', 8);
            $table->string('arrival', 8);
            $table->string('aircraft_registration');
            $table->string('station', 16);
            $table->text('encrypted_signing_key');
            $table->dateTime('created_at');
            $table->unique(['pilot_id', 'request_id']);
        });

        Schema::create('opencmu_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignUuid('session_id')->constrained('opencmu_sessions');
            $table->uuid('event_id');
            $table->unsignedSmallInteger('contract_version');
            $table->string('event_type', 8);
            $table->dateTime('observed_at');
            $table->dateTime('received_at');
            $table->string('source', 24);
            $table->string('sender', 16);
            $table->char('payload_hash', 64);
            $table->unique(['session_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opencmu_events');
        Schema::dropIfExists('opencmu_sessions');
    }
};
