<?php

use App\Actions\Mandats\SuspendreMandat;
use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\ConfirmerFiche;
use App\Actions\Pages\ConstaterAccord;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\PageConfirmation;
use App\Models\PublicationAgreement;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;

function exempleAccord(): array
{
    $site = Campus::factory()->publiee()->enRelecture()->create(['label' => 'Centre', 'public_number' => 615932, 'public_slug' => 'les-palmiers', 'shifts' => ['matin']]);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $decideur = agentInterne('decideur');
    $publication = agentInterne('publication');
    $public = '/ecoles/les-palmiers-615932/';

    return compact('site', 'direction', 'decideur', 'publication', 'public');
}

function consentementTelephone(Campus $site, SchoolMembership $mandat): array
{
    return ['accord' => '1', 'numero' => '+242 00 000 00 00', 'preuve' => app(AccordDePublication::class)->preuve($site, $mandat, RubriquePublique::Telephone)];
}

function deciderAccord(User $acteur, PublicationAgreement $item, string $geste, int $revision)
{
    return test()->actingAs($acteur)->withSession(preuveDeSecondFacteur($acteur))
        ->post(route('admin.accords.traiter', $item), compact('geste', 'revision'));
}

test('la confirmation de la fiche ne remplace ni l’accord ni la vérification, et suit ce que l’école publie elle-même', function () {
    ['site' => $site,'direction' => $direction,'decideur' => $decideur,'publication' => $publication,'public' => $public] = exempleAccord();
    $this->freezeSecond();
    $info = route('ecole.page.confirmer', $site->public_number);
    $preuve = app(ConfirmerFiche::class)->empreinte($site);
    $this->actingAs($direction->user)->get($info)->assertOk()->assertSee($preuve);
    $this->post($info, ['confirmation' => '1', 'preuve' => $preuve])->assertRedirect();
    $this->assertDatabaseCount('publication_agreements', 0);
    $this->get($public)->assertSeeText('Tenue par l’école')->assertDontSee('Téléphone public');
    $url = route('ecole.page.accords.index', [$site->public_number, 'telephone']);
    $this->get(route('ecole.page.espace', $site->public_number))->assertSee($url);
    $champs = consentementTelephone($site, $direction);
    $this->get($url)->assertOk()->assertSee($champs['preuve']);
    $this->post($url, [...$champs, 'accord' => '0'])->assertSessionHasErrors('accord');
    $this->post($url, [...$champs, 'numero' => '2420000000'])->assertSessionHasErrors('numero');
    $this->post($url, $champs)->assertSessionHasNoErrors()->assertRedirect($url);
    $this->post($url, $champs)->assertConflict();
    $item = PublicationAgreement::sole();
    expect($item->agreed_at->getTimestamp())->toBe(now()->getTimestamp())->and($item->intact())->toBeTrue();
    $this->get($url)->assertOk()->assertSee('Envoyé à NTanova');
    $this->get($public)->assertDontSee('242000000000');
    deciderAccord($publication, $item, 'publier', 1)->assertConflict();
    deciderAccord($publication, $item, 'verifier', 1)->assertForbidden();
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))->get(route('admin.accords'))->assertOk()->assertSee('+242 00 000 00 00');
    deciderAccord($decideur, $item, 'verifier', 1)->assertRedirect();
    $this->get($public)->assertDontSee('242000000000');
    deciderAccord($decideur, $item, 'publier', 2)->assertForbidden();
    deciderAccord($publication, $item, 'publier', 2)->assertRedirect();
    $html = $this->get($public)->assertSee('+242000000000')->assertSeeText('Tenue par l’école')
        ->assertDontSee($direction->user->email)->assertDontSee($item->id)->assertDontSee($direction->id)->getContent();
    $this->actingAs($direction->user)->post($info, ['confirmation' => '1', 'preuve' => $preuve])->assertConflict();
    expect(PageConfirmation::count())->toBe(1);
    $this->assertDatabaseCount('page_proposals', 0);
    Http::fake(['*' => Http::sequence()->push(str_replace('+242 00 000 00 00', '+242 00 000 00 01', $html))->push(str_replace('data-edition="1"', 'data-edition="0"', $html))->push($html)]);
    config(['app.url' => 'http://localhost']);
    $revision = $item->refresh()->revision;
    foreach ([1, 2] as $essai) {
        $this->artisan('pages:constater')->assertSuccessful();
        expect($item->refresh()->status)->toBe('diffuse')->and($item->check_attempts)->toBe($essai)->and($item->observed_at)->toBeNull();
        $this->travel(15)->minutes();
    }
    $this->artisan('pages:constater')->assertSuccessful();
    expect($item->refresh()->status)->toBe('constate')->and($item->observed_at)->not->toBeNull()
        // Le formulaire de retrait déjà ouvert à l'école reste valable.
        ->and($item->revision)->toBe($revision)
        ->and(Activity::where('log_name', 'accords')->get()->toJson())->not->toContain('242000000000');
});

test('la délégation téléphonique vaut pour cette fonction, cette école et ce campus uniquement', function () {
    ['site' => $site,'direction' => $direction,'decideur' => $decideur,'publication' => $publication] = exempleAccord();
    $homonyme = Campus::factory()->publiee()->enRelecture()->create(['label' => $site->label]);
    $homonyme->institution->update(['name' => $site->institution->name]);
    $autre = Campus::factory()->publiee()->enRelecture()->for($site->institution)->create();
    $personne = User::factory()->create();
    $page = SchoolMembership::factory()->gestionnaire($site)->for($personne)->create();
    $fonction = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'campus_id' => $site->id, 'permissions' => ['telephone.autoriser']]);
    $contact = SchoolMembership::factory()->gestionnaire($site)->for($personne)->create(['role' => RoleEcole::Personnel, 'school_function_id' => $fonction->id]);
    $this->actingAs($personne);
    $champs = consentementTelephone($site, $contact);
    foreach ([[$page, $site], [$direction, $site], [$contact, $homonyme], [$contact, $autre]] as [$mandat,$lieu]) {
        $url = route('accords.index', [$mandat, $lieu, 'telephone']);
        $this->get($url)->assertNotFound();
        $this->post($url, $champs)->assertNotFound();
    }
    $this->get(route('horaires.fiche', [$contact, $site]))->assertNotFound();
    $this->get(route('accords.confirmer', [$contact, $site]))->assertNotFound();
    $this->post(route('accords.index', [$contact, $site, 'telephone']), $champs)->assertSessionHasNoErrors();
    $item = PublicationAgreement::sole();
    deciderAccord($decideur, $item, 'verifier', 1)->assertRedirect();
    $fonction->forceFill(['revision' => 2, 'permissions' => []])->save();
    deciderAccord($publication, $item, 'publier', 2)->assertNotFound();
    $fonction->forceFill(['revision' => 3, 'permissions' => ['telephone.autoriser']])->save();
    deciderAccord($publication, $item, 'publier', 2)->assertConflict();
    $this->actingAs($direction->user)->post(route('accords.retirer', [$direction, $site, 'telephone', $item]), ['revision' => 2, 'retrait' => 1])->assertRedirect();
    deciderAccord($publication, $item, 'publier', 2)->assertConflict();
    $page->forceFill(['can_authorize_public_phone' => true])->save();
    $this->actingAs($personne)->get(route('accords.index', [$page, $site, 'telephone']))
        ->assertRedirect(route('ecole.page.accords.index', [$site->public_number, 'telephone', 'mandat' => $page->id]));
    $this->actingAs($personne)->get(route('ecole.page.accords.index', [$site->public_number, 'telephone', 'mandat' => $page->id]))->assertOk();
});

test('le changement de contenu après accord, le cumul des rôles et la suspension bloquent la publication', function () {
    ['site' => $site,'direction' => $direction,'decideur' => $decideur,'publication' => $publication] = exempleAccord();
    $auteur = agentInterne();
    $direction->forceFill(['user_id' => $auteur->id])->save();
    $action = app(AccordDePublication::class);
    $item = $action->donner($auteur, $direction->id, $site->id, RubriquePublique::Telephone, consentementTelephone($site, $direction));
    deciderAccord($auteur, $item, 'verifier', 1)->assertForbidden();
    deciderAccord($decideur, $item, 'verifier', 1)->assertRedirect();
    deciderAccord($auteur, $item, 'publier', 2)->assertForbidden();
    $initial = $item->payload;
    $item->forceFill(['payload' => ['numero' => '242000000001']])->save();
    deciderAccord($publication, $item, 'publier', 2)->assertConflict();
    $item->forceFill(['payload' => $initial])->save();
    app(SuspendreMandat::class)->handle($direction, 'Vérification');
    deciderAccord($publication, $item, 'publier', 2)->assertNotFound();
});

test('le retrait pendant la lecture anonyme prime, la réouverture ne republie aucun accord', function () {
    ['site' => $site,'direction' => $direction,'decideur' => $decideur,'publication' => $publication,'public' => $public] = exempleAccord();
    $action = app(AccordDePublication::class);
    $item = $action->donner($direction->user, $direction->id, $site->id, RubriquePublique::Telephone, consentementTelephone($site, $direction));
    $action->traiter($decideur, $item->id, 'verifier', 1);
    $action->traiter($publication, $item->id, 'publier', 2);
    $html = $this->get($public)->assertSee('242000000000')->getContent();
    Http::fake(function () use ($publication, $site, $html) {
        app(ChangerPublication::class)->handle($publication, $site->id, $site->page_version, 'Retrait fictif', true);

        return Http::response($html);
    });
    expect(app(ConstaterAccord::class)->handle($item->refresh()))->toBeFalse()
        ->and($item->refresh()->status)->toBe('retire');
    $this->get($public)->assertNotFound();
    app(ChangerPublication::class)->handle($publication, $site->id, $site->refresh()->page_version, 'Ouverture à l’examen', false);
    expect(PublicationAgreement::query()->affiches()->count())->toBe(0);
    deciderAccord($publication, $item, 'publier', 2)->assertConflict();
});

it('retire le contact à la fin de la journée autorisée sans retirer le numéro relevé sur l’enseigne', function () {
    $this->travelTo(now('Africa/Brazzaville')->setTime(20, 0));
    ['site' => $site,'direction' => $mandat,'decideur' => $decideur,'publication' => $publication,'public' => $url] = exempleAccord();
    $site->forceFill(['signboard_phone' => '242000000111', 'surveyed_at' => now()])->save();
    $champs = consentementTelephone($site, $mandat) + ['fin' => now('Africa/Brazzaville')->toDateString()];
    $this->actingAs($mandat->user)->post(route('accords.donner', [$mandat, $site, 'telephone']), $champs)->assertRedirect();
    $item = PublicationAgreement::sole();
    deciderAccord($decideur, $item, 'verifier', 1)->assertRedirect();
    deciderAccord($publication, $item, 'publier', 2)->assertRedirect();
    $this->get($url)->assertOk()->assertSee('tel:+242000000000')->assertDontSee('tel:+242000000111');
    $this->travel(4)->hours();
    $this->get($url)->assertOk()->assertDontSee('242000000000')->assertSee('tel:+242000000111')->assertSeeText('Numéro relevé sur l’enseigne');
});
