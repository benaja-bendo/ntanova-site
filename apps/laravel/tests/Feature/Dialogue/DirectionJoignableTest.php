<?php

use App\Actions\Dialogue\DirectionJoignable;
use App\Models\Campus;
use App\Models\SchoolMembership;
use App\Models\User;

test('le contact dépend de la direction du bon site, sans utiliser le rôle de gestionnaire', function () {
    $centre = Campus::factory()->publiee()->create(['public_number' => 523480, 'public_slug' => 'centre']);
    $nord = Campus::factory()->for($centre->institution)->publiee()->create(['public_number' => 523481, 'public_slug' => 'nord']);
    $action = app(DirectionJoignable::class);
    SchoolMembership::factory()->gestionnaire($centre)->create();
    $responsable = SchoolMembership::factory()->directeurDuSite($nord)->create();

    expect($action->handle($centre))->toBeFalse()
        ->and($action->handle($nord))->toBeTrue()
        ->and($action->handle($nord, $responsable->user))->toBeFalse();

    SchoolMembership::factory()->directeurEtablissement($centre->institution)->create();
    expect($action->handle($centre))->toBeTrue()->and($action->handle($nord, $responsable->user))->toBeTrue();
});

test('la direction doit pouvoir ouvrir elle-même ce site au moment de la demande', function (string $etat) {
    $this->freezeTime();
    $site = Campus::factory()->publiee()->create(['public_number' => 523482, 'public_slug' => 'centre']);
    $direction = SchoolMembership::factory()->directeurEtablissement($site->institution)->create();

    match ($etat) {
        'compte non vérifié' => $direction->user->forceFill(['email_verified_at' => null])->save(),
        'échu' => $direction->forceFill(['ends_at' => now()])->save(),
        'futur' => $direction->forceFill(['starts_at' => now()->addDay()])->save(),
        'suspendu' => $direction->update(['status' => 'suspendu']),
        'retiré' => $direction->update(['status' => 'retire', 'revoked_at' => now()]),
        'page retirée' => $site->update(['publication' => 'retiree', 'retired_at' => now()]),
        'site suspendu' => $site->forceFill(['private_status' => 'suspendu'])->save(),
        'site supprimé' => $site->delete(),
        'école supprimée' => $site->institution->delete(),
    };

    expect(app(DirectionJoignable::class)->handle($site))->toBeFalse();
    $this->actingAs(User::factory()->create())->get(route('dialogue.ecrire', $site->public_number))->assertNotFound();
})->with(['compte non vérifié', 'échu', 'futur', 'suspendu', 'retiré', 'page retirée', 'site suspendu', 'site supprimé', 'école supprimée']);
