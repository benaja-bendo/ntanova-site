<?php

use App\Actions\Pages\BrouillonDeFrais;
use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\Institution;
use App\Models\RepresentationRequest;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use App\Support\Enseignement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** Un site sans libellé se nomme par son lieu, partout et sans rien écrire en base. */
$site = fn (array $champs): Campus => (new Campus)->forceFill(['id' => fake()->uuid(), 'institution_id' => 'ecole', ...$champs]);

test('le nom d’un site suit une seule règle', function (array $champs, string $nom, string $avecVille) use ($site) {
    DB::enableQueryLog();
    expect($site($champs)->displayName())->toBe($nom)
        ->and($site($champs)->nomEtVille())->toBe($avecVille)
        ->and(DB::getQueryLog())->toBe([]);
})->with([
    'libellé' => [['label' => 'Site du marché', 'city' => 'Pointe-Noire', 'district' => 'Tié-Tié', 'public_number' => 700003], 'Site du marché', 'Site du marché (Pointe-Noire)'],
    'libellé qui dit déjà la ville' => [['label' => 'Campus de Brazzaville', 'city' => 'Brazzaville'], 'Campus de Brazzaville', 'Campus de Brazzaville'],
    'arrondissement et ville' => [['city' => 'Brazzaville', 'district' => 'Moungali', 'public_number' => 700001], 'Moungali, Brazzaville', 'Moungali, Brazzaville'],
    'quartier avant arrondissement' => [['city' => 'Brazzaville', 'district' => 'Moungali', 'neighbourhood' => 'Plateau des 15 ans'], 'Plateau des 15 ans, Brazzaville', 'Plateau des 15 ans, Brazzaville'],
    'sans quartier' => [['city' => 'Oyo', 'public_number' => 700001], 'Oyo', 'Oyo'],
    'numéro seul' => [['public_number' => 700001], 'nº 700001', 'nº 700001'],
    'brouillon sans rien' => [[], 'lieu à préciser', 'lieu à préciser'],
]);

test('deux lieux d’une école au même nom se distinguent par leur numéro', function () use ($site) {
    $moungali = ['city' => 'Brazzaville', 'district' => 'Moungali'];
    $sites = collect([
        $site([...$moungali, 'public_number' => 700003]), $site([...$moungali, 'public_number' => 700004]), $site($moungali),
        $site(['city' => 'Oyo', 'public_number' => 700005]), $site([...$moungali, 'institution_id' => 'autre', 'public_number' => 700006]),
    ]);

    expect($sites->map(fn (Campus $lieu): string => $lieu->displayName($sites))->all())->toBe([
        'Moungali, Brazzaville · nº 700003', 'Moungali, Brazzaville · nº 700004', 'Moungali, Brazzaville · sans numéro', 'Oyo', 'Moungali, Brazzaville',
    ]);
});

test('un nombre s’écrit avec son vrai pluriel', function () {
    expect(Enseignement::nombre(0, 'formation active', 'formations actives'))->toBe('0 formation active')
        ->and(Enseignement::nombre(1, 'formation active', 'formations actives'))->toBe('1 formation active')
        ->and(Enseignement::nombre(5, 'formation active', 'formations actives'))->toBe('5 formations actives');
});

test('aucune vue ni aucun geste n’écrit « Site sans nom »', function () {
    $fautifs = collect([resource_path('views'), app_path()])->flatMap(fn (string $dossier) => File::allFiles($dossier))
        ->filter(fn (SplFileInfo $fichier): bool => str_contains(File::get($fichier->getPathname()), 'Site sans nom'));

    expect($fautifs->map->getRelativePathname()->all())->toBe([]);
});

test('les écrans d’une école nomment le lieu par son quartier et sa ville', function () {
    $ecole = Institution::factory()->create(['name' => 'Centre Les Palmiers']);
    $lieu = Campus::factory()->publiee()->for($ecole)->create(['public_slug' => 'palmiers', 'public_number' => 700001, 'city' => 'Brazzaville', 'district' => 'Moungali']);
    CampusCycle::factory()->for($lieu)->create(['cycle' => 'autre_formation']);
    CampusProgram::factory()->count(5)->for($lieu)->create();
    $direction = SchoolMembership::factory()->directeurDuSite($lieu)->create();
    $membre = SchoolMembership::factory()->gestionnaire($lieu)->create();
    $this->actingAs($direction->user);

    foreach ([
        AdressesEcole::espace($direction), AdressesEcole::maPage($lieu, $direction), AdressesEcole::rubrique($lieu, 'photos', $direction),
        AdressesEcole::equipe($direction), AdressesEcole::accords($lieu, RubriquePublique::Frais, $direction),
    ] as $adresse) {
        $this->get($adresse)->assertOk()->assertSeeText('Moungali, Brazzaville')->assertDontSeeText('Site sans nom');
    }

    $this->withSession(['prix_prepares.'.$lieu->id => ['base' => app(BrouillonDeFrais::class)->base($lieu, null), 'tarifs' => [['cycle' => 'primaire', 'annee' => '2026-2027', 'mode' => 'exact', 'montant' => '15000', 'periode' => 'mois']]]])
        ->get(AdressesEcole::accords($lieu, RubriquePublique::Frais, $direction))
        ->assertSeeText('J’autorise NTanova à publier ces prix pour Centre Les Palmiers · Moungali, Brazzaville · nº 700001, au nom de l’établissement.');
    $this->get(AdressesEcole::maPage($lieu, $direction))->assertSeeText('5 formations')->assertDontSeeText('(s)');
    $this->get(AdressesEcole::espace($direction))->assertDontSeeText('Brazzaville · Moungali')->assertDontSeeText('(s)');
    $this->get(AdressesEcole::equipe($direction))->assertSeeText($membre->user->name);
});

test('l’équipe et l’administration distinguent deux lieux au même nom', function () {
    $ecole = Institution::factory()->create(['name' => 'Institut du Grand Marché']);
    [$premier, $second] = collect([700003, 700004])->map(fn (int $numero): Campus => Campus::factory()->publiee()->for($ecole)
        ->create(['public_slug' => 'grand-marche', 'public_number' => $numero, 'city' => 'Brazzaville', 'district' => 'Moungali']))->all();
    $direction = SchoolMembership::factory()->directeurEtablissement($ecole)->create();
    $membre = SchoolMembership::factory()->gestionnaire($second)->create();

    $this->actingAs($direction->user);
    $this->get(AdressesEcole::equipe($direction))->assertOk()->assertSeeText('Moungali, Brazzaville · nº 700004');
    $this->get(AdressesEcole::invitations($direction))->assertOk()
        ->assertSeeText('Moungali, Brazzaville · nº 700003')->assertSeeText('Moungali, Brazzaville · nº 700004');

    $agent = agentInterne();
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    $this->get(route('admin.invitations.index'))->assertOk()->assertSeeText('Moungali, Brazzaville · nº 700003');
    $this->get(route('admin.catalogue.index'))->assertOk()->assertSeeText('nº 700003')->assertSeeText('Brazzaville · Moungali');
    $this->get(route('admin.catalogue.site', $premier))->assertOk()->assertDontSeeText('Site sans nom');
});

test('la liste des demandes et le catalogue disent où se trouve une école sans libellé', function () {
    $lieu = Campus::factory()->create(['publication' => Publication::Brouillon]);
    RepresentationRequest::factory()->create(['campus_id' => $lieu->id]);
    $agent = agentInterne();
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));

    $this->get(route('admin.representation.index'))->assertOk()->assertSeeText($lieu->institution->name.' · lieu à préciser')->assertDontSeeText('Site sans nom');
    $this->get(route('admin.catalogue.index'))->assertOk()->assertSeeText('lieu à préciser');
});
