<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_requests', function (Blueprint $table): void {
            // La référence communiquée n'est jamais un droit de lecture.
            $table->string('id', 11)->primary();
            $table->string('kind', 12);
            $table->string('state', 16)->default('recue');
            $table->foreignUuid('campus_id')->nullable()->constrained()->nullOnDelete();
            $table->string('key_hash', 64)->nullable()->index();
            $table->integer('current_revision')->default(1);
            $table->integer('row_version')->default(1);
            $table->string('reply_channel', 12);
            $table->string('reply_state', 16);
            $table->date('replied_on')->nullable();
            $table->string('decision', 32)->nullable();
            $table->timestamp('received_at');
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable()->index();
            $table->timestamp('spam_since')->nullable()->index();
            $table->timestamp('notice_due_at')->nullable()->index();
            $table->integer('notice_attempts')->default(0);
            $table->timestamp('notified_at')->nullable();
            $table->text('versions');
            $table->text('handling');
            $table->index(['state', 'received_at', 'id']);
        });

        DB::statement(<<<'SQL'
            alter table public_requests
            add constraint public_requests_reference check (
                id ~ '^[CAR]-[2-9A-HJ-NP-Z]{4}-[2-9A-HJ-NP-Z]{4}$'
                and left(id, 1) = case kind when 'contact' then 'C' when 'retrait' then 'R' else 'A' end
            ),
            add constraint public_requests_kind check (kind in ('contact','absente','erreur','retrait')),
            add constraint public_requests_state check (
                state in ('recue','indesirable','ouverte','en_attente','close')
                and (state = 'close') = (closed_at is not null)
                and (state = 'indesirable') = (spam_since is not null)
                and (state <> 'close' or (decision is not null and reply_state <> 'a_faire'))
                and current_revision between 1 and 1000 and row_version > 0
            ),
            add constraint public_requests_reply check (
                reply_channel in ('non','whatsapp','email')
                and reply_state in ('non_demandee','a_faire','faite','impossible')
                and (reply_channel = 'non') = (reply_state = 'non_demandee')
                and (reply_state = 'faite') = (replied_on is not null)
                and (kind <> 'retrait' or reply_channel <> 'non')
            )
            SQL);
    }

    public function down(): void
    {
        if (DB::table('public_requests')->exists()) {
            throw new LogicException('Conserver les messages reçus avant tout retour de schéma.');
        }
        Schema::drop('public_requests');
    }
};
