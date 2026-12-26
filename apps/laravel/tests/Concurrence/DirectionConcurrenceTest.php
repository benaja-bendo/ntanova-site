<?php

use App\Actions\Gouvernance\NommerDirection;
use App\Enums\StatutInvitation;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Validation\ValidationException;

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
