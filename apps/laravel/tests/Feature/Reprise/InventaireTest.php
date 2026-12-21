<?php

use App\Actions\Reprise\ReprendreDepuisSupabase;
use App\Exceptions\RepriseImpossible;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

/** @return array{Connection,string,string} */
function invitationFictive(): array
{
    $source = Source::preparer();
    $titulaire = Source::compte($source);
    $ecole = Source::etablissement($source);
    $site = Source::site($source, $ecole);
    $mandat = Source::mandat($source, $titulaire, $ecole, $site, 'tient_la_page', 'retire');
    $invitation = (string) Str::uuid();
    $source->table('prive.school_invitations')->insert([
        'id' => $invitation, 'status' => 'acceptee', 'role' => 'tient_la_page', 'institution_id' => $ecole,
        'campus_id' => $site, 'membership_id' => $mandat, 'accepted_by' => $titulaire,
        'email' => 'invitation@exemple.test', 'token_hash' => 'jeton-prive',
    ]);

    return [$source, $site, $mandat];
}

test('le solde distingue tables absentes, invitations et fichiers de travail sans les activer', function () {
    Mail::fake();
    Queue::fake();
    [$source, $site, $mandat] = invitationFictive();
    $attente = (string) Str::uuid();
    $source->table('prive.school_invitations')->insert([
        'id' => $attente, 'status' => 'en_attente', 'campus_id' => $site, 'email' => 'attente@exemple.test',
    ]);
    $source->table('prive.school_invitations')->insert([
        'status' => 'acceptee', 'campus_id' => $site, 'membership_id' => Str::uuid(),
    ]);
    $source->table('prive.school_invitation_mails')->insert([
        'invitation_id' => $attente, 'state' => 'en_cours', 'lease_token' => Str::uuid(),
    ]);
    $source->table('public.missions')->insert([
        ['campus_id' => $site, 'status' => 'open'], ['campus_id' => $site, 'status' => 'done'],
    ]);
    $source->table('public.field_submission_photos')->insert([
        'submission_id' => Str::uuid(), 'role' => 'brochure', 'storage_path' => 'releves/prospectus-prive.webp',
    ]);
    $source->table('public.campus_media')->insert([
        'campus_id' => $site, 'kind' => 'gallery', 'storage_path' => 'ecoles/photo-privee.webp', 'is_public' => false,
    ]);
    $avant = Source::instantane($source);
    $action = app(ReprendreDepuisSupabase::class);
    foreach ([false, true] as $reprendre) {
        $rapport = $action->handle(true, $reprendre, false, fn () => null);
        expect($rapport->nombres())->toMatchArray([
            'inventaire.invitations' => 3, 'inventaire.invitations_attente' => 1,
            'invitations.rapprochees' => 1, 'invitations.sans_mandat' => 1, 'inventaire.courriers' => 1,
            'inventaire.missions' => 2, 'inventaire.missions_ouvertes' => 1, 'inventaire.photos_releves' => 1,
            'inventaire.medias_prives' => 1, 'indisponible.fichiers_source' => 1,
        ]);
        expect(implode("\n", $rapport->lignes()))->toContain('Non mesuré', 'storage.objects')
            ->not->toContain('jeton-prive', '@exemple.test', 'prospectus-prive', 'photo-privee');
    }

    expect(Source::instantane($source))->toBe($avant);
    expect(SchoolMembership::query()->findOrFail($mandat)->status->value)->toBe('retire');
    $this->assertDatabaseCount('school_invitations', 0);
    $this->assertDatabaseCount('campus_media', 0);
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

test('la copie ne valide jamais une invitation qui contredit un mandat', function (string $champ) {
    [$source] = invitationFictive();
    $source->table('prive.school_invitations')->update([$champ => $champ === 'role' ? 'responsable' : Str::uuid()]);

    expect(fn () => app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null))
        ->toThrow(RepriseImpossible::class, 'contredit le mandat');
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('school_memberships', 0);
    $this->assertDatabaseCount('import_snapshots', 0);
})->with(['role', 'institution_id', 'campus_id', 'accepted_by']);

test('une permission directe apparue dans la cible interdit le rejeu des anciens droits', function () {
    invitationFictive();
    $reprise = app(ReprendreDepuisSupabase::class);
    $reprise->handle(true, false, false, fn () => null);
    $user = User::query()->sole();
    $user->givePermissionTo(Permission::findOrCreate('temoin', 'web'));

    expect(fn () => $reprise->handle(true, true, false, fn () => null))
        ->toThrow(RepriseImpossible::class, 'model_has_permissions');
    $this->assertDatabaseCount('model_has_permissions', 1);
});
