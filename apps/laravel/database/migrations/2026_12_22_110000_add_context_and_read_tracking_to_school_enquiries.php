<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_enquiries', function (Blueprint $table): void {
            $table->string('context_kind', 24)->nullable()->after('context_label');
            $table->string('program_public_code', 80)->nullable()->after('context_kind');
            $table->string('group_code', 80)->nullable()->after('program_public_code');
            $table->string('class_code', 80)->nullable()->after('group_code');
            $table->json('context_snapshot')->nullable()->after('class_code');
            $table->timestampTz('visitor_read_at')->nullable()->after('answered_at');
            $table->timestampTz('school_read_at')->nullable()->after('visitor_read_at');
        });
    }

    public function down(): void
    {
        Schema::table('school_enquiries', function (Blueprint $table): void {
            $table->dropColumn([
                'context_kind',
                'program_public_code',
                'group_code',
                'class_code',
                'context_snapshot',
                'visitor_read_at',
                'school_read_at',
            ]);
        });
    }
};
