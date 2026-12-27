<?php

use App\Enums\Role;
use App\Models\Campus;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use App\Models\SchoolReport;
use App\Models\SchoolReportPhoto;
use App\Models\User;
use Dom\HTMLDocument;
use Dom\HTMLElement;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

beforeEach(function () {
    Route::middleware('web')->group(base_path('routes/terrain.php'));
    Route::getRoutes()->refreshNameLookups();
    Role::Relais->preparer();
    $this->relais = User::factory()->create(['name' => 'Lou Terrain']);
    $this->relais->assignRole(Role::Relais->value);
    $this->agent = agentInterne('fondateur');
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
    $this->photographier = fn (SchoolReport $releve) => (new SchoolReportPhoto)->forceFill([
        'id' => (string) Str::uuid(), 'school_report_id' => $releve->id, 'role' => 'signboard', 'path' => 'releves/fictif.png', 'sha256' => hash('sha256', $releve->id),
        'mime' => 'image/png', 'size' => 10, 'width' => 640, 'height' => 480, 'taken_at' => '2026-12-05T09:30:00.000Z', 'subjects' => [],
    ])->save();
    $this->relever = function (array $preuve = [], bool $photo = true): SchoolReport {
        $releve = SchoolReport::factory()->create(['author_id' => $this->relais->id, 'origin' => 'relais', 'school_name' => 'École Savorgnan', 'evidence' => $preuve + [
            'type' => 'releve', 'prisLe' => '2026-12-05T09:30:00.000Z', 'position' => ['latitude' => -4.79, 'longitude' => 11.86], 'precisionM' => 12,
        ]]);
        if ($photo) {
            ($this->photographier)($releve);
        }

        return $releve;
    };
    $this->bloc = fn (SchoolReport $releve, array $suite = []): HTMLElement => HTMLDocument::createFromString(
        $this->get(route('admin.signalements.examiner', [$releve, ...$suite]))->assertOk()->getContent(), LIBXML_NOERROR
    )->querySelector('#fiche #gain');
    $this->accepter = fn (SchoolReport $releve, array $champs = []) => $this->post(route('admin.signalements.decider', $releve), $champs + [
        'revision' => 1, 'geste' => 'creer', 'message' => 'Merci.', 'nom' => $releve->school_name, 'type' => 'privee', 'ville' => 'Ouesso', 'compare' => '1',
    ]);
});

it('propose 500 FCFA quand la règle est remplie, et les compte à l’acceptation', function () {
    $releve = ($this->relever)();
    $bloc = ($this->bloc)($releve);
    expect($bloc->querySelector('[name=crediter_relais]')->hasAttribute('checked'))->toBeTrue()
        ->and($bloc->querySelector('[name=montant_relais]')->getAttribute('value'))->toBe('500')
        ->and($bloc->textContent)->toContain("500\u{A0}FCFA seront comptés à Lou Terrain.", 'Enseigne en photo, nom relevé, position à 12 m, école nouvelle.');

    ($this->accepter)($releve, ['crediter_relais' => '1', 'montant_relais' => '500', 'gain_lu' => $bloc->querySelector('[name=gain_lu]')->getAttribute('value')])
        ->assertSessionHas('status', fn (string $dit): bool => str_contains($dit, "500\u{A0}FCFA comptés à Lou Terrain."));
    expect(RelayPayoutCredit::sole())->relay_id->toBe($this->relais->id)->amount_xaf->toBe(500)->source_id->toBe($releve->id)
        ->reason->toBe('Relevé accepté : École Savorgnan');

    // Accepté une fois, il ne s'accepte plus.
    ($this->accepter)($releve, ['crediter_relais' => '1', 'montant_relais' => '500'])->assertConflict();
    expect(RelayPayoutCredit::count())->toBe(1);
});

it('dit ce qui manque, sans rien cocher, et ne compte rien d’office', function (array $preuve, bool $photo, string $manque) {
    $releve = ($this->relever)($preuve, $photo);
    $bloc = ($this->bloc)($releve);
    expect($bloc->querySelector('[name=crediter_relais]')->hasAttribute('checked'))->toBeFalse()
        ->and($bloc->querySelector('ul')->textContent)->toBe($manque)
        // Compté quand même, le relevé garde ses manques à l'écran : ils ne se lisent pas comme des raisons de payer.
        ->and($bloc->querySelector('ul')->previousElementSibling->textContent)->toBe('Hors de ta règle :')
        ->and($bloc->textContent)->toContain('Rien ne sera compté.');
    ($this->accepter)($releve)->assertSessionHas('status', fn (string $dit): bool => str_contains($dit, 'Rien n’a été compté au relais.'));
    expect(RelayPayoutCredit::count())->toBe(0);
})->with([
    'trop loin' => [['precisionM' => 80], true, 'Position à 80 m : au-delà de 50 m'],
    'juste au-delà' => [['precisionM' => 50.4], true, 'Position à 51 m : au-delà de 50 m'],
    'sans précision' => [['precisionM' => null], true, 'Position sans précision connue'],
    'sans position' => [['position' => null], true, 'Aucune position'],
    'sans enseigne' => [[], false, 'Pas de photo de l’enseigne'],
]);

it('50 m tout juste remplit la règle', function () {
    expect(($this->bloc)(($this->relever)(['precisionM' => 50]))->querySelector('[name=crediter_relais]')->hasAttribute('checked'))->toBeTrue();
});

it('une école déjà connue n’est pas nouvelle : jamais cochée d’office, le fondateur garde le choix et le montant', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 700401, 'public_slug' => 'savorgnan']);
    $releve = ($this->relever)();
    $bloc = ($this->bloc)($releve, ['site' => $site->id]);
    expect($bloc->querySelector('[name=crediter_relais]')->hasAttribute('checked'))->toBeFalse()
        ->and($bloc->textContent)->toContain('École déjà en ligne : elle n’est pas nouvelle');

    $envoi = ['geste' => 'rattacher', 'site' => $site->id, 'crediter_relais' => '1'];
    ($this->accepter)($releve, $envoi + ['montant_relais' => ''])->assertSessionHasErrors('montant_relais');
    ($this->accepter)($releve, $envoi + ['montant_relais' => '-5'])->assertSessionHasErrors('montant_relais');
    ($this->accepter)($releve, $envoi + ['montant_relais' => '1 500'])->assertSessionHasNoErrors();
    expect(RelayPayoutCredit::sole())->amount_xaf->toBe(1500)->reason->toContain('choisi hors règle');
});

it('une photo arrivée pendant la lecture se relit avant d’accepter', function () {
    $releve = ($this->relever)(photo: false);
    $lu = ($this->bloc)($releve)->querySelector('[name=gain_lu]')->getAttribute('value');
    ($this->photographier)($releve);
    $this->from(route('admin.signalements.examiner', $releve))->followingRedirects();
    $page = ($this->accepter)($releve, ['gain_lu' => $lu])->assertOk()->assertSeeText('Le relevé a changé pendant ta lecture');
    expect($releve->refresh()->status)->toBe('soumis')->and(Campus::count())->toBe(0)
        ->and(HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelector('#gain [name=crediter_relais]')->hasAttribute('checked'))->toBeTrue();
});

it('une correction ne se compte jamais, même si l’envoi le demande', function () {
    $releve = ($this->relever)(['type' => 'correction']);
    $bloc = ($this->bloc)($releve);
    expect($bloc->querySelector('input'))->toBeNull()->and($bloc->textContent)->toContain('Une correction ne se compte jamais');
    ($this->accepter)($releve, ['crediter_relais' => '1', 'montant_relais' => '500'])->assertSessionHasNoErrors();
    expect($releve->refresh()->status)->toBe('rattache')->and(RelayPayoutCredit::count())->toBe(0);
});

it('le relais ne lit aucun montant, ni gain ni versement', function () {
    $releve = ($this->relever)();
    ($this->accepter)($releve, ['crediter_relais' => '1', 'montant_relais' => '7531'])->assertSessionHasNoErrors();
    $versement = new RelayPayoutTransfer;
    $versement->forceFill(['relay_id' => $this->relais->id, 'amount_xaf' => 2468, 'paid_on' => '2026-12-05', 'recorded_by' => $this->agent->id])->save();

    $this->actingAs($this->relais)->withHeader('X-Relais-Auteur', $this->relais->id);
    foreach (['/api/v1/moi', '/api/v1/moi/releves', route('relais'), route('mon-compte')] as $adresse) {
        $lu = $this->get($adresse)->assertOk()->getContent();
        // Tirés au hasard, un identifiant, une empreinte ou le jeton de session peuvent contenir « fcfa » ou « 7531 » : eux seuls sont ôtés.
        $lu = preg_replace(['/\b[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\b/', '/\b[0-9a-f]{64}\b/'], '', str_replace(session()->token(), '', $lu));
        expect($lu)->not->toMatch('/7.?531|2.?468|FCFA|montant|versement|amount_xaf/iu');
    }
    expect(json_encode($releve->refresh()->dialogue, JSON_THROW_ON_ERROR))->not->toContain('7531', 'FCFA');
});
