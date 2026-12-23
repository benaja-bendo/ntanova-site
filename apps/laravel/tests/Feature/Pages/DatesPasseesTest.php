<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Support\Enseignement;
use Dom\HTMLDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

/** La même page, lue à deux dates, dit deux choses justes. Le jour est celui de Brazzaville, une heure après l'heure universelle. */
beforeEach(function () {
    $etape = fn (string $cle, ?string $debut, ?string $fin = null): array => ['step' => $cle, 'starts_on' => $debut, 'ends_on' => $fin, 'label' => null];
    $annee = fn (string $annee, array $etapes): array => ['school_year' => $annee, 'declared_on' => '2024-06-01', 'documents' => [], 'steps' => $etapes];
    $this->site = Campus::factory()->publiee()->create([
        'public_slug' => 'la-traversee', 'public_number' => 700003, 'city' => 'Pointe-Noire',
        'admissions' => [
            $annee('2024-2025', [$etape('dossiers', '2024-07-01', '2024-08-15'), $etape('rentree', '2024-10-01')]),
            $annee('2027-2028', [$etape('dossiers', '2027-08-01', '2027-09-10'), $etape('rentree', '2027-10-04')]),
        ],
    ]);
    $this->lire = function (string $instant): HTMLDocument {
        $this->travelTo(Carbon::parse($instant, 'Africa/Brazzaville'));

        return HTMLDocument::createFromString($this->get($this->site->adressePublique())->assertOk()->getContent(), LIBXML_NOERROR);
    };
    $this->lignes = fn (string $instant): array => collect(($this->lire)($instant)->querySelectorAll('#inscriptions [data-etape]'))
        ->map(fn ($ligne): string => str($ligne->textContent)->squish()->value())->all();
});

test('le premier du mois s’écrit « 1er », partout', function () {
    expect(Enseignement::date('2027-08-01'))->toBe('1er août 2027')
        ->and(Enseignement::date('2027-08-11'))->toBe('11 août 2027')
        ->and(Enseignement::date(Carbon::parse('2027-07-31 23:30', 'UTC')))->toBe('1er août 2027')
        ->and(Enseignement::date(null))->toBeNull();

    $fautifs = collect([resource_path('views'), app_path()])->flatMap(fn (string $dossier) => File::allFiles($dossier))
        ->filter(fn (SplFileInfo $fichier): bool => str_contains(File::get($fichier->getPathname()), "translatedFormat('j F"));
    expect($fautifs->map->getRelativePathname()->values()->all())->toBe([]);
});

test('une étape dit si elle vient, si elle a lieu ou si elle est finie', function (string $instant, string $dossiers, string $rentree) {
    expect(array_slice(($this->lignes)($instant), 0, 2))->toBe([$dossiers, $rentree]);
})->with([
    'la veille' => ['2027-07-31 23:59', 'Dépôt des dossiers · À venir · du 1er août 2027 au 10 septembre 2027', 'Rentrée · À venir · le 4 octobre 2027'],
    'le premier jour, à minuit' => ['2027-08-01 00:00', 'Dépôt des dossiers · En ce moment · du 1er août 2027 au 10 septembre 2027', 'Rentrée · À venir · le 4 octobre 2027'],
    'le dernier jour' => ['2027-09-10 23:59', 'Dépôt des dossiers · En ce moment · du 1er août 2027 au 10 septembre 2027', 'Rentrée · À venir · le 4 octobre 2027'],
    'le lendemain' => ['2027-09-11 00:00', 'Dépôt des dossiers · Terminé · du 1er août 2027 au 10 septembre 2027', 'Rentrée · À venir · le 4 octobre 2027'],
    'le jour de la rentrée' => ['2027-10-04 08:00', 'Dépôt des dossiers · Terminé · du 1er août 2027 au 10 septembre 2027', 'Rentrée · En ce moment · le 4 octobre 2027'],
]);

test('une année finie se replie, l’année utile reste en premier', function () {
    $page = ($this->lire)('2026-12-23 12:00');
    $section = $page->getElementById('inscriptions');
    $repli = $section->querySelector('details');

    expect($section->querySelector('h3')->textContent)->toBe('2027-2028')
        ->and($repli->hasAttribute('open'))->toBeFalse()
        ->and($repli->querySelector('summary')->textContent)->toBe('Années précédentes')
        ->and($repli->querySelector('h3')->textContent)->toBe('2024-2025')
        ->and($repli->textContent)->toContain('Terminé')->toContain('du 1er juillet 2024 au 15 août 2024')
        ->and($section->textContent)->not->toContain('Aucune date annoncée');
});

test('sans année à venir, la page dit qu’aucune date n’est annoncée et garde les anciennes', function () {
    // Le 31 juillet, l'année scolaire court encore. Le 1er août, elle est finie.
    expect(($this->lire)('2028-07-31 12:00')->querySelector('#inscriptions > h3')?->textContent)->toBe('2027-2028');
    $section = ($this->lire)('2028-08-01 12:00')->getElementById('inscriptions');

    expect($section->textContent)->toContain('Aucune date annoncée pour les prochaines inscriptions.')
        ->and(collect($section->querySelectorAll('details h3'))->map->textContent->all())->toBe(['2027-2028', '2024-2025']);
});

test('un dépôt commencé sans date de fin n’est dit ni ouvert ni terminé', function () {
    $this->site->forceFill(['admissions' => [['school_year' => '2026-2027', 'declared_on' => '2026-06-01', 'steps' => [
        ['step' => 'dossiers', 'starts_on' => '2026-08-01', 'ends_on' => null, 'label' => null], ['step' => 'rentree', 'starts_on' => '2026-10-01', 'ends_on' => null, 'label' => null],
    ]]]])->save();

    expect(($this->lignes)('2026-12-23 12:00'))->toBe(['Dépôt des dossiers · depuis le 1er août 2026, fin non précisée', 'Rentrée · Terminé · le 1er octobre 2026']);
});

test('un groupe dit s’il a commencé', function (string $instant, string $phrase) {
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'autre_formation']);
    $groupe = ['code' => 'anglais-soir', 'title' => 'Débutants du soir', 'starts_on' => '2027-01-05', 'ends_on' => '2027-06-30', 'full' => false, 'slots' => []];
    CampusProgram::factory()->for($this->site)->create(['title' => 'Anglais', 'sessions' => [$groupe]]);

    $page = ($this->lire)($instant);
    expect(str($page->querySelector('[data-groupe="anglais-soir"] p')->textContent)->squish()->value())->toBe($phrase)
        ->and(Enseignement::debutGroupe($groupe))->toBe($phrase);
})->with([
    'la veille' => ['2027-01-04 23:59', 'Commence le 5 janvier 2027'],
    'le premier jour' => ['2027-01-05 00:00', 'Commence le 5 janvier 2027'],
    'le lendemain' => ['2027-01-06 00:00', 'A commencé le 5 janvier 2027'],
]);
