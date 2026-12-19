<?php

use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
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
