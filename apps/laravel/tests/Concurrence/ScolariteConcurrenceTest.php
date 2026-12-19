<?php

use App\Models\AcademicGroup;
use App\Models\AcademicLink;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\SchoolMembership;
use App\Models\User;

test('invitation scolaire et demande simultanées donnent un seul lien en attente de la personne', function () {
    $site = Campus::factory()->publiee()->create(['label' => 'Centre', 'public_number' => 615932, 'public_slug' => 'les-palmiers']);
    $inscription = Enrollment::factory()->for(AcademicGroup::factory()->for($site), 'groupe')->create();
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $personne = User::factory()->create();
    $resultats = $this->jouerEnSimultane([
        ['demander-lien', ['site' => $site->id, 'reference' => $inscription->dossier->reference, 'annee' => $inscription->school_year, 'compte' => $personne->id]],
        ['inviter-lien', ['site' => $site->id, 'inscription' => $inscription->id, 'email' => $personne->email, 'acteur' => $direction->user_id, 'mandat' => $direction->id, 'methode' => 'dossier_appel', 'verification' => 1, 'repondre_avant' => now()->addDays(3)->toDateString()]],
    ]);
    expect(array_column($resultats, 'ok'))->toBe([true, true])
        ->and($resultats[0]['valeur'])->toBe($resultats[1]['valeur'])
        ->and(AcademicLink::sole()->status)->toBe('invitation')
        ->and(AcademicLink::sole()->accepted_at)->toBeNull();
});
