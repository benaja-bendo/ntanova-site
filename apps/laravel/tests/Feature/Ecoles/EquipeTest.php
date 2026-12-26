<?php

use App\Actions\Invitations\AccepterInvitation;
use App\Actions\Mandats\DeleguerFonction;
use App\Actions\Mandats\QuitterEcole;
use App\Actions\Mandats\RetirerMandat;
use App\Actions\Mandats\SuspendreMandat;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(fn () => Notification::fake());

function exempleEquipe(): array
{
    $site = Campus::factory()->create();
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $fonction = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'campus_id' => $site->id]);
    $agent = User::factory()->create();
    $champs = ['email' => $agent->email, 'site' => $site->id, 'fonction' => $fonction->id, 'version' => 1];

    return compact('site', 'direction', 'fonction', 'agent', 'champs');
}

test('la mission peut commencer après l’échéance de l’invitation, puis se ferme sans tâche programmée', function () {
    ['site' => $site,'direction' => $direction,'fonction' => $fonction,'agent' => $agent,'champs' => $champs] = exempleEquipe();
    $debut = now()->addDays(18)->startOfMinute();
    $fin = $debut->copy()->addWeeks(2);
    $format = fn ($date) => $date->copy()->timezone('Africa/Brazzaville')->format('Y-m-d\TH:i');
    // L'accès composé par l'école se confie depuis l'écran d'invitation, avec les modèles.
    $this->actingAs($direction->user)->get(AdressesEcole::invitations($direction))->assertOk()->assertSee($fonction->name);
    $this->post(route('equipe.inviter', $direction), [...$champs, 'debut' => $format($debut), 'fin' => $format($fin)])->assertSessionHasNoErrors();
    $invitation = SchoolInvitation::sole();
    expect($invitation->expires_at->lt($debut))->toBeTrue();
    $this->get(route('equipe.index', $direction))->assertSee($agent->email);
    $this->actingAs($agent)->get(route('mon-compte'))->assertSee($fonction->name)->assertSee('Début le');
    $this->post(route('mon-compte.invitations.accepter', $invitation))->assertSessionHasNoErrors();
    $mandat = $agent->schoolMemberships()->sole();
    $fiche = route('horaires.fiche', [$mandat, $site]);
    $this->get($fiche)->assertNotFound();
    $this->travelTo($debut);
    $this->get($fiche)->assertOk();
    $this->get(route('equipe.index', $mandat))->assertNotFound();
    $this->travelTo($fin->copy()->subSecond());
    $this->get($fiche)->assertOk();
    $this->travelTo($fin);
    $this->post($fiche, ['geste' => 'envoyer', 'horaires' => ['matin'], 'envoi' => (string) Str::uuid(), 'version' => 0])->assertNotFound();
    $this->get(route('acces.index'))->assertSee('Échu');
    expect($agent->can('propose', [$site, $mandat]))->toBeFalse();
    $this->assertDatabaseCount('page_proposals', 0);
});

test('la direction ne dépasse ni son site ni sa durée et les changements invalident les anciennes invitations', function () {
    ['site' => $site,'direction' => $direction,'fonction' => $fonction,'agent' => $agent,'champs' => $champs] = exempleEquipe();
    $autre = Campus::factory()->for($site->institution)->create();
    $url = route('equipe.inviter', $direction);
    $this->actingAs($direction->user)->post($url, [...$champs, 'site' => $autre->id])->assertNotFound();
    $direction->forceFill(['ends_at' => now()->addDays(4)])->save();
    $this->post($url, $champs)->assertSessionHasErrors('fonction');
    $this->post($url, [...$champs, 'fin' => now()->addDays(10)->format('Y-m-d\TH:i')])->assertSessionHasErrors('fonction');
    $champs['fin'] = now()->addDays(2)->format('Y-m-d\TH:i');
    $this->post($url, $champs)->assertSessionHasNoErrors();
    $invitation = SchoolInvitation::sole();
    $fonction->forceFill(['revision' => 2, 'permissions' => ['page.consulter']])->save();
    expect(fn () => app(AccepterInvitation::class)->handle($invitation->id, $agent))->toThrow(InvitationImpossible::class);
    $this->post($url, $champs)->assertConflict();
    $this->post($url, [...$champs, 'version' => 2])->assertSessionHasNoErrors();
    $seconde = SchoolInvitation::query()->pending()->sole();
    app(RetirerMandat::class)->handle($direction, 'Fin de mission');
    expect(fn () => app(AccepterInvitation::class)->handle($seconde->id, $agent))->toThrow(InvitationImpossible::class);
    expect($agent->schoolMemberships()->count())->toBe(0);
});

test('suspension, rétablissement et retrait ne touchent qu’une variante et son historique reste limité à la bonne direction', function () {
    ['site' => $site,'direction' => $direction,'fonction' => $fonction,'agent' => $agent,'champs' => $champs] = exempleEquipe();
    $voisin = Campus::factory()->for($site->institution)->create();
    $autre = SchoolMembership::factory()->directeurDuSite($voisin)->create();
    $autreFonction = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'name' => 'Autre rôle']);
    $premiere = app(DeleguerFonction::class)->handle($direction->user, $direction->id, $champs);
    $deuxieme = app(DeleguerFonction::class)->handle($direction->user, $direction->id, [...$champs, 'fonction' => $autreFonction->id]);
    $a = app(AccepterInvitation::class)->handle($premiere->id, $agent);
    $b = app(AccepterInvitation::class)->handle($deuxieme->id, $agent);
    $url = route('equipe.modifier', [$direction, $a]);
    $historique = route('equipe.historique', [$direction, $a]);
    $this->actingAs($autre->user)->get(route('equipe.historique', [$autre, $a]))->assertNotFound();
    $this->get($historique)->assertNotFound();
    $this->actingAs($direction->user)->get(route('equipe.index', $direction))->assertSee($agent->name);
    foreach (['suspendre', 'retablir', 'retirer'] as $i => $geste) {
        $this->post($url, ['revision' => $i + 1, 'geste' => $geste, 'motif' => 'Décision confidentielle du Centre'])->assertSessionHasNoErrors();
        expect($agent->can('propose', [$site, $a]))->toBe($i === 1)->and($agent->can('propose', [$site, $b]))->toBeTrue();
    }
    $this->get($historique)->assertOk()->assertSee('Décision confidentielle du Centre');
    $this->post($url, ['revision' => 4, 'geste' => 'retablir', 'motif' => 'Tentative tardive'])->assertConflict();
    $this->actingAs($agent)->post(route('mon-compte.invitations.accepter', $premiere))->assertRedirect();
    $this->get(route('ecole.espace', $a))->assertNotFound();
    $this->get(route('ecole.espace', $b))->assertOk();
    expect($agent->schoolMemberships()->count())->toBe(2);
});

test('une délégation privée autorisée reste accessible sans vitrine', function () {
    ['site' => $site,'direction' => $direction,'agent' => $agent,'champs' => $champs] = exempleEquipe();
    $site->update(['publication' => 'retiree', 'retired_at' => now()]);
    $invitation = app(DeleguerFonction::class)->handle($direction->user, $direction->id, $champs);
    $this->actingAs($agent)->get(route('mon-compte'))->assertSee($invitation->id);
    $this->post(route('mon-compte.invitations.accepter', $invitation))->assertSessionHasNoErrors();
    $droit = $agent->schoolMemberships()->sole();
    $this->get(route('ecole.espace', $droit))->assertOk();
    $this->get(route('horaires.fiche', [$droit, $site]))->assertNotFound();
});

test('un retrait rend caduque une seconde invitation pour le même poste, sans fermer les autres fonctions', function () {
    ['site' => $site,'direction' => $direction,'agent' => $agent,'champs' => $champs] = exempleEquipe();
    $deleguer = app(DeleguerFonction::class);
    $premiere = $deleguer->handle($direction->user, $direction->id, $champs);
    $acces = app(AccepterInvitation::class)->handle($premiere->id, $agent);
    $doublon = $deleguer->handle($direction->user, $direction->id, $champs);
    $autre = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'name' => 'Autre rôle']);
    $autrePoste = $deleguer->handle($direction->user, $direction->id, [...$champs, 'fonction' => $autre->id]);
    app(RetirerMandat::class)->handle($acces, 'Fin de mission', $direction->user);
    expect(fn () => app(AccepterInvitation::class)->handle($doublon->id, $agent))->toThrow(InvitationImpossible::class);
    expect(app(AccepterInvitation::class)->handle($autrePoste->id, $agent)->school_function_id)->toBe($autre->id);
});

test('une invitation envoyée avant une suspension ne rouvre rien quand la mission suspendue arrive à échéance', function () {
    ['direction' => $direction,'agent' => $agent,'champs' => $champs] = exempleEquipe();
    $deleguer = fn (array $options = []) => app(DeleguerFonction::class)->handle($direction->user, $direction->id, [...$champs, ...$options]);
    $fin = now()->addDays(5)->startOfMinute();
    $acces = app(AccepterInvitation::class)->handle($deleguer(['fin' => $fin->copy()->timezone('Africa/Brazzaville')->format('Y-m-d\TH:i')])->id, $agent);
    $ancienne = $deleguer();
    $this->travel(1)->days();
    app(SuspendreMandat::class)->handle($acces, 'Contrôle en cours', $direction->user);
    $this->travelTo($fin);
    expect(fn () => app(AccepterInvitation::class)->handle($ancienne->id, $agent))->toThrow(InvitationImpossible::class)
        ->and($agent->schoolMemberships()->open()->count())->toBe(0);
    // Proposée après la suspension, une mission est une nouvelle décision.
    $this->travel(1)->minutes();
    expect(app(AccepterInvitation::class)->handle($deleguer()->id, $agent)->etatLisible())->toBe('Actif');
});

test('quitter l’école ferme la mission acceptée et annule celle qui attend encore', function () {
    ['site' => $site,'direction' => $direction,'agent' => $agent,'champs' => $champs] = exempleEquipe();
    $deleguer = app(DeleguerFonction::class);
    $acces = app(AccepterInvitation::class)->handle($deleguer->handle($direction->user, $direction->id, $champs)->id, $agent);
    $autre = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'name' => 'Autre rôle']);
    $attente = $deleguer->handle($direction->user, $direction->id, [...$champs, 'fonction' => $autre->id]);
    $ailleurs = SchoolMembership::factory()->gestionnaire()->for($agent)->create();
    $depart = app(QuitterEcole::class);
    $preuve = $depart->handle($agent, $site->institution_id, null)['preuve'];
    $depart->handle($agent, $site->institution_id, null, $preuve);
    expect(fn () => app(AccepterInvitation::class)->handle($attente->id, $agent))->toThrow(InvitationImpossible::class)
        ->and($acces->refresh()->etatLisible())->toBe('Retiré')
        ->and($agent->schoolMemberships()->open()->sole()->id)->toBe($ailleurs->id);
});
