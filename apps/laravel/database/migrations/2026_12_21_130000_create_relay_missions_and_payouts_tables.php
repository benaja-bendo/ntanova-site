<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relay_missions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('relay_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('campus_id')->nullable()->constrained('campuses')->restrictOnDelete();
            $table->string('city', 120);
            $table->string('sector', 160)->nullable();
            $table->string('title', 160);
            $table->text('instructions')->nullable();
            $table->integer('amount_xaf')->default(0);
            $table->string('status', 20)->default('ouverte');
            $table->foreignUuid('assigned_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->text('close_note')->nullable();
            $table->timestamps();

            $table->index(['relay_id', 'status', 'id']);
            $table->index(['status', 'id']);
        });

        DB::statement(<<<'SQL'
            alter table relay_missions
                add constraint relay_missions_valides check (
                    status in ('ouverte','terminee','impossible','annulee')
                    and amount_xaf >= 0 and amount_xaf <= 10000000
                    and (status = 'ouverte') = (closed_at is null)
                    and (closed_at is null) = (closed_by is null)
                )
            SQL);

        Schema::create('relay_payout_credits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('relay_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 24);
            $table->uuid('source_id')->nullable();
            $table->integer('amount_xaf');
            $table->date('earned_on');
            $table->string('reason', 160);
            $table->foreignUuid('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 200)->nullable();
            $table->timestamps();

            $table->index(['relay_id', 'earned_on']);
        });

        DB::statement(<<<'SQL'
            alter table relay_payout_credits
                add constraint relay_payout_credits_valides check (
                    kind in ('releve','mission','hors_application')
                    and amount_xaf > 0 and amount_xaf <= 10000000
                    and char_length(btrim(reason)) between 2 and 160
                    and (cancelled_at is null) = (cancel_reason is null)
                    and (cancelled_at is null) = (cancelled_by is null)
                )
            SQL);
        DB::statement('create unique index relay_payout_credits_source_unique on relay_payout_credits (kind, source_id) where source_id is not null and cancelled_at is null');

        Schema::create('relay_payout_transfers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('relay_id')->constrained('users')->restrictOnDelete();
            $table->integer('amount_xaf');
            $table->date('paid_on');
            $table->string('reference', 80)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignUuid('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 200)->nullable();
            $table->timestamps();

            $table->index(['relay_id', 'paid_on']);
        });

        DB::statement(<<<'SQL'
            alter table relay_payout_transfers
                add constraint relay_payout_transfers_valides check (
                    amount_xaf > 0 and amount_xaf <= 10000000
                    and (cancelled_at is null) = (cancel_reason is null)
                    and (cancelled_at is null) = (cancelled_by is null)
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::table('relay_missions')->exists() || DB::table('relay_payout_credits')->exists() || DB::table('relay_payout_transfers')->exists()) {
            throw new LogicException('Des missions ou écritures de paie existent. Restaurer une sauvegarde avant retour.');
        }
        Schema::drop('relay_payout_transfers');
        Schema::drop('relay_payout_credits');
        Schema::drop('relay_missions');
    }
};
