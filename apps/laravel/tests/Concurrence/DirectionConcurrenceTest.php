<?php

use App\Actions\Gouvernance\NommerDirection;
use App\Enums\StatutInvitation;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

test('deux désignations simultanées conservent le titulaire et une seule invitation', function () {
    $direction = SchoolMembership::factory()->create();
    $envoyer = fn (string $email) => ['nomination', ['acteur' => compteAdministrateur()->id, 'ecole' => $direction->institution_id, 'sortant' => $direction->id, 'email' => $email]];
    $resultats = $this->jouerEnSimultane([$envoyer('une@exemple.test'), $envoyer('deux@exemple.test')]);
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(1)
        ->and(array_column($resultats, 'classe'))->toBe([ValidationException::class])
        ->and(SchoolInvitation::query()->pending()->sole()->predecessor_id)->toBe($direction->id)
        ->and(SchoolMembership::query()->open()->sole()->id)->toBe($direction->id);
});

test('accepter et annuler une passation datée en même temps ne laissent jamais le poste sans personne', function () {
    $sortant = SchoolMembership::factory()->create();
    [$agent, $entrant] = [compteAdministrateur(), User::factory()->create()];
    $invitation = app(NommerDirection::class)->handle($agent, $sortant->institution, ['email' => $entrant->email, 'site' => null, 'sortant' => $sortant->id, 'canal' => 'appel',
        'date' => today()->toDateString(), 'note' => 'Appel fictif', 'confirmation' => '1', 'effet' => now()->addDays(2)->format('Y-m-d\TH:i')]);
    $resultats = $this->jouerEnSimultane([
        ['accepter', ['invitation' => $invitation->id, 'compte' => $entrant->id]],
        ['annuler', ['invitation' => $invitation->id, 'auteur' => $agent->id]],
    ]);
    $this->verifierRefusPropres($resultats);
    $acceptee = $invitation->refresh()->status === StatutInvitation::Acceptee;
    expect([$resultats[0]['ok'], $resultats[1]['ok']])->toBe([$acceptee, ! $acceptee])
        ->and($sortant->refresh()->ends_at !== null)->toBe($acceptee)
        ->and(SchoolMembership::query()->whereNull('revoked_at')->count())->toBe($acceptee ? 2 : 1);
});

test('rendre le poste et désigner de nouveau après une invitation expirée ne se mélangent pas', function () {
    $sortant = SchoolMembership::factory()->create();
    $agent = compteAdministrateur();
    $expiree = app(NommerDirection::class)->handle($agent, $sortant->institution, ['email' => User::factory()->create()->email, 'site' => null, 'sortant' => $sortant->id, 'canal' => 'appel',
        'date' => today()->toDateString(), 'note' => 'Appel fictif', 'confirmation' => '1', 'effet' => now()->addDays(20)->format('Y-m-d\TH:i')]);
    $expiree->forceFill(['expires_at' => now()->subMinute()])->save();
    $resultats = $this->jouerEnSimultane([
        ['nomination', ['acteur' => $agent->id, 'ecole' => $sortant->institution_id, 'sortant' => $sortant->id, 'email' => 'nouvelle@exemple.test']],
        ['annuler', ['invitation' => $expiree->id, 'auteur' => $agent->id]],
    ]);
    $this->verifierRefusPropres($resultats);
    // La nouvelle désignation part dans les deux ordres, sans date : la direction en place reste jusqu'à la réponse.
    expect($resultats[0]['ok'])->toBeTrue()->and($sortant->refresh()->ends_at)->toBeNull()
        ->and(SchoolInvitation::query()->pending()->sole()->email)->toBe('nouvelle@exemple.test')
        ->and($expiree->refresh()->succession_cancelled_at)->not->toBeNull();
});

test('fermer son compte et accepter une invitation en même temps ne laisse aucun accès à un compte fermé', function () {
    $personne = User::factory()->create();
    $invitation = SchoolInvitation::factory()->gestionnaire(Campus::factory()->create())->create(['email' => $personne->email]);
    $resultats = $this->jouerEnSimultane([
        ['accepter', ['invitation' => $invitation->id, 'compte' => $personne->id]],
        ['fermer-compte', ['compte' => $personne->id]],
        ['fermer-compte', ['compte' => $personne->id]],
    ]);
    $this->verifierRefusPropres($resultats);
    expect([$resultats[1]['ok'], $resultats[2]['ok']])->toBe([true, true])->and($personne->refresh()->closed_at)->not->toBeNull()
        ->and(SchoolMembership::query()->where('user_id', $personne->id)->whereNull('revoked_at')->exists())->toBeFalse()
        ->and($invitation->refresh()->status)->toBe($resultats[0]['ok'] ? StatutInvitation::Acceptee : StatutInvitation::Annulee)
        ->and(Activity::query()->where('event', 'compte_ferme')->count())->toBe(1);
});
