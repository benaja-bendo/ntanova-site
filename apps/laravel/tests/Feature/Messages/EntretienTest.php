<?php

use App\Actions\Messages\Alerter;
use App\Mail\AlerteMessage;
use App\Models\PublicRequest;
use Illuminate\Support\Facades\Mail;

it('envoie une seule alerte interne sans texte ni coordonnées avec le transport de test', function () {
    config(['contributions.alerte' => 'admin@exemple.test', 'mail.default' => 'array']);
    $demande = PublicRequest::factory()->create();
    PublicRequest::factory()->create(['state' => 'indesirable', 'spam_since' => now()]);
    PublicRequest::factory()->create(['notice_due_at' => null]);
    $this->artisan('messages:alerter')->assertSuccessful();
    expect($demande->refresh()->notified_at)->not->toBeNull()->and(app(Alerter::class)->handle())->toBe(0);
    $html = (new AlerteMessage($demande->id))->render();
    expect($html)->toContain('/admin/messages/'.$demande->id)->not->toContain('Question fictive');
    expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(1);
});

it('réessaie une alerte en échec sans enregistrer le contenu de l’exception', function () {
    config(['contributions.alerte' => 'admin@exemple.test']);
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('adresse confidentielle'));
    $demande = PublicRequest::factory()->create();
    expect(app(Alerter::class)->handle())->toBe(0)->and(app(Alerter::class)->handle())->toBe(0);
    expect($demande->refresh()->notice_error)->toBe('transport')->and($demande->notice_attempts)->toBe(1)
        ->and($demande->notice_lease)->toBeNull()->and($demande->notified_at)->toBeNull();
});

it('purge les demandes closes depuis douze mois et les indésirables après trente jours', function () {
    $active = PublicRequest::factory()->create(['received_at' => now()->subYears(2)]);
    $recente = PublicRequest::factory()->create(['state' => 'indesirable', 'spam_since' => now()->subDays(29)]);
    PublicRequest::factory()->create(['state' => 'indesirable', 'spam_since' => now()->subDays(31)]);
    PublicRequest::factory()->create(['state' => 'close', 'decision' => 'traitee', 'closed_at' => now()->subMonths(13)]);
    $this->artisan('messages:purger')->assertSuccessful();
    $this->assertDatabaseCount('public_requests', 2);
    $this->assertModelExists($active);
    $this->assertModelExists($recente);
});
