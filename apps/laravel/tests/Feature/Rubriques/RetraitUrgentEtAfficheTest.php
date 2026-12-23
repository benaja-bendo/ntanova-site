<?php

use App\Actions\Pages\ConfirmerFiche;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\Institution;
use App\Models\PageConfirmation;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Support\AdressesPubliques;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 19:14:00', 'UTC'));
    $this->site = Campus::factory()->for(Institution::factory()->create(['name' => 'Les Palmiers fictifs']))->publiee()->create([
        'public_number' => 620011, 'public_slug' => 'les-palmiers', 'label' => null,
        'public_phone' => '242061112233', 'public_phone_agreed_on' => '2026-12-01', 'signboard_phone' => null,
        'landmark' => 'Face au marché fictif',
    ]);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
});

function retirerLeNumero(Campus $site): void
{
    test()->post(route('ecole.ma-page.retrait-urgent', [test()->direction, $site]), [
        'rubrique' => 'telephone', 'cible' => '242061112233', 'motif' => 'Numéro fictif réattribué',
    ])->assertSessionHasNoErrors()->assertRedirect();
}

it('dit après un retrait urgent que le numéro n’est plus visible, à quelle heure, et le redit au retour', function () {
    $this->actingAs($this->direction->user);
    retirerLeNumero($this->site);
    $this->travelTo(CarbonImmutable::parse('2026-12-23 21:00:00', 'UTC'));

    $this->get(route('ecole.page.hub', 620011))->assertOk()
        ->assertSeeText("Votre numéro n’est plus visible depuis 20\u{A0}h\u{A0}14.")
        ->assertSeeText('Vérifier sur la page publique')
        ->assertDontSeeText('Un autre numéro reste affiché')
        // Le numéro masqué n'est plus annoncé comme public, ni proposé à un second retrait.
        ->assertDontSeeText('Numéro public actuel')->assertDontSeeText('Numéro autorisé à la publication');
    $this->get($this->site->adressePublique().'/')->assertOk()->assertDontSeeText('06 111 22 33');

    $this->travelTo(CarbonImmutable::parse('2026-12-24 09:00:00', 'UTC'));
    $this->get(route('ecole.page.hub', 620011))->assertSeeText("Votre numéro n’est plus visible depuis le 23 décembre 2026 à 20\u{A0}h\u{A0}14.");
});

it('dit quel numéro reste affiché et où le numéro retiré reste écrit', function () {
    $this->site->forceFill(['signboard_phone' => '242060000099', 'landmark' => 'Appelez le 06 111 22 33 devant le marché'])->save();
    $this->actingAs($this->direction->user);
    retirerLeNumero($this->site);

    $this->get(route('ecole.page.hub', 620011))->assertOk()
        ->assertSeeText('Depuis 20 h 14, votre numéro ne sert plus à vous appeler, mais il reste écrit dans : le repère.')
        ->assertDontSeeText('Votre numéro n’est plus visible')
        ->assertSeeText("Un autre numéro reste affiché : +242\u{A0}06\u{A0}000\u{A0}00\u{A0}99.")
        ->assertSeeText('Numéro public actuel');
});

it('ferme les accords d’avant le retrait urgent, et garde celui que l’école redonne ensuite', function () {
    $agents = ['decideur' => agentInterne('decideur'), 'publication' => agentInterne('publication')];
    $accord = fn (array $etat): PublicationAgreement => PublicationAgreement::factory()->for($this->site)->create([
        'membership_id' => $this->direction->id, 'author_id' => $this->direction->user_id, 'section' => RubriquePublique::Telephone, 'payload' => ['numero' => '242061112233'], ...$etat,
    ]);
    $avant = $accord([
        'status' => 'constate', 'verified_by' => $agents['decideur']->id, 'verified_at' => now(),
        'published_by' => $agents['publication']->id, 'published_at' => now(), 'observed_at' => now(),
    ]);
    $this->travel(1)->minutes();
    $this->actingAs($this->direction->user);
    retirerLeNumero($this->site);
    $this->travel(1)->minutes();
    $apres = $accord(['edition' => 2]);
    $item = CampusSectionProposal::sole();
    foreach (['decideur' => ['agir', ['geste' => 'approuver']], 'publication' => ['publier', []]] as $role => [$route, $champs]) {
        $agent = $agents[$role];
        $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
            ->post(route('admin.rubriques.'.$route, [$this->site, $item]), $champs + ['revision' => $item->refresh()->revision])->assertSessionHasNoErrors();
    }

    expect($avant->refresh()->status)->toBe('retire')->and($apres->refresh()->closed_at)->toBeNull();
});

it('dit la même chose pour une photo retirée en urgence', function () {
    $media = CampusMedia::factory()->for($this->site)->create(['kind' => 'cover']);
    $this->actingAs($this->direction->user)->post(route('ecole.ma-page.retrait-urgent', [$this->direction, $this->site]), [
        'rubrique' => 'photos', 'cible' => $media->id, 'motif' => 'Visage visible',
    ])->assertSessionHasNoErrors();

    $this->get(route('ecole.page.hub', 620011))->assertOk()
        ->assertSeeText("La photo retirée n’est plus visible depuis 20\u{A0}h\u{A0}14.")
        ->assertDontSee('value="'.$media->id.'"', false)->assertDontSeeText('Votre numéro n’est plus visible');
});

it('donne l’affiche à la page confirmée, et dit avant cela comment l’obtenir', function () {
    $affiche = AdressesPubliques::absolue('partage/affiche/620011/');
    $confirmer = 'href="'.route('ecole.page.confirmer', 620011);
    $attente = 'L’affiche à imprimer sera disponible après la confirmation de la page par la direction.';
    $ecrans = [route('ecole.page.espace', 620011), route('ecole.page.hub', 620011)];

    foreach ($ecrans as $ecran) {
        $this->actingAs($this->direction->user)->get($ecran)->assertOk()
            ->assertSeeText($attente)->assertDontSee('partage/affiche', false)->assertSee($confirmer, false);
    }
    $equipe = SchoolMembership::factory()->gestionnaire($this->site)->create();
    foreach ($ecrans as $ecran) {
        $this->actingAs($equipe->user)->get($ecran)->assertOk()
            ->assertSeeText($attente)->assertDontSee($confirmer, false)->assertDontSeeText('Confirmer la page');
    }

    PageConfirmation::factory()->create(['campus_id' => $this->site->id, 'membership_id' => $this->direction->id, 'fingerprint' => app(ConfirmerFiche::class)->presentation($this->site->fresh())['empreinte']]);
    foreach ([...$ecrans, route('ecole.page.confirmer', 620011)] as $ecran) {
        $html = $this->actingAs($this->direction->user)->get($ecran)->assertOk()->assertDontSeeText($attente)->getContent();
        $lien = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('a[href="'.$affiche.'"]');
        expect($lien?->textContent)->toBe('Imprimer l’affiche de votre école')
            ->and($lien?->getAttribute('target'))->toBe('_blank');
    }

    $this->site->update(['publication' => 'retiree', 'retired_at' => now()]);
    $this->get(route('ecole.page.espace', 620011))->assertOk()
        ->assertDontSee('partage/affiche', false)->assertDontSeeText($attente);
});

it('imprime une affiche dont le code et l’adresse courte ouvrent la page de l’école', function () {
    PageConfirmation::factory()->create(['campus_id' => $this->site->id, 'membership_id' => $this->direction->id, 'fingerprint' => app(ConfirmerFiche::class)->presentation($this->site->fresh())['empreinte']]);

    $html = $this->get('/partage/affiche/620011/')->assertOk()
        ->assertSeeText('Les Palmiers fictifs')->assertSee('@media print', false)->getContent();
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $adresse = $doc->querySelector('main a')->getAttribute('href');

    expect($doc->querySelector('button[data-imprimer]')?->textContent)->toBe('Imprimer')
        ->and($html)->not->toContain('onclick')
        ->and($adresse)->toBe(AdressesPubliques::absolue('ecoles/620011/'))
        ->and($doc->querySelector('main a')->textContent)->toBe(preg_replace('#^https?://|/$#', '', $adresse));
    $code = (new Writer(new ImageRenderer(new RendererStyle(480, 4), new SvgImageBackEnd)))->writeString($adresse);
    expect($this->get('/partage/qr/620011.svg')->getContent())->toBe($code);
    $this->get('/ecoles/620011/')->assertRedirect($this->site->adressePublique().'/');
});
