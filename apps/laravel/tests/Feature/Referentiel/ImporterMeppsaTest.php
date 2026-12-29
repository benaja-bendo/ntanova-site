<?php

use App\Http\Controllers\CarteController;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusExternalLink;
use App\Models\CampusProgram;
use App\Models\ExternalRegistryEntry;
use App\Models\GeoDivision;
use App\Models\Institution;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

function preparerDivisionsCongo(): array
{
    $congo = GeoDivision::forceCreate([
        'id' => (string) Str::uuid7(), 'parent_id' => null, 'level' => 0, 'kind' => 'country',
        'country_code' => 'CG', 'name' => 'Congo', 'slug' => 'congo', 'path' => 'congo',
    ]);
    $depts = [];
    foreach (['Pointe-Noire' => 'pointe-noire', 'Brazzaville' => 'brazzaville', 'Niari' => 'niari', 'Lékoumou' => 'lekoumou'] as $nom => $slug) {
        $depts[$slug] = GeoDivision::forceCreate([
            'id' => (string) Str::uuid7(), 'parent_id' => $congo->id, 'level' => 1, 'kind' => 'department',
            'country_code' => 'CG', 'name' => $nom, 'slug' => $slug, 'path' => 'congo.'.str_replace('-', '_', $slug),
        ]);
    }
    $pnr = GeoDivision::forceCreate([
        'id' => (string) Str::uuid7(), 'parent_id' => $depts['pointe-noire']->id, 'level' => 2, 'kind' => 'city',
        'country_code' => 'CG', 'name' => 'Pointe-Noire', 'slug' => 'pointe-noire', 'path' => 'congo.pointe_noire.pointe_noire',
    ]);
    $loandjili = GeoDivision::forceCreate([
        'id' => (string) Str::uuid7(), 'parent_id' => $pnr->id, 'level' => 3, 'kind' => 'arrondissement',
        'country_code' => 'CG', 'name' => 'Loandjili', 'slug' => 'loandjili', 'path' => 'congo.pointe_noire.pointe_noire.loandjili',
    ]);

    return compact('congo', 'depts', 'pnr', 'loandjili');
}

function ecrireJeuMeppsaTemporaire(array $entrees, array $correspondances = [], array $classification = []): array
{
    $dir = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()).'/ntanova-meppsa-test-'.getmypid().'-'.Str::random(6);
    File::ensureDirectoryExists($dir);
    $json = $dir.'/registre.json';
    file_put_contents($json, json_encode($entrees, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

    $corrPath = null;
    if ($correspondances !== []) {
        $corrPath = $dir.'/correspondances.csv';
        $lignes = ['ntanova;etat;classe;zone;code;ministere;cycles_meppsa;niveaux;cycles_communs;codes_en_concurrence;sites_en_concurrence;fiche'];
        foreach ($correspondances as $c) {
            $lignes[] = implode(';', [$c['ntanova'], 'publiee', $c['classe'], 'congo', $c['code'], $c['ministere'], 'Collège', 'college', 'college', '1', '1', 'https://annuaire.meppsa.cg/etablissements/'.$c['code']]);
        }
        file_put_contents($corrPath, implode("\n", $lignes)."\n");
    }

    $classPath = null;
    if ($classification !== []) {
        $classPath = $dir.'/registre-6642.csv';
        $lignes = ['code;nom;departement;cycles;type;classe;sites;reserve;fiche'];
        foreach ($classification as $cl) {
            $lignes[] = implode(';', [$cl['code'], $cl['nom'], $cl['departement'], 'Primaire', 'Non précisé', $cl['classe'], '', '', '']);
        }
        file_put_contents($classPath, implode("\n", $lignes)."\n");
    }

    return [$dir, $json, $corrPath, $classPath];
}

test('l’import e-MEPPSA exclut les candidats libres, dédoublonne, n’invente aucune série ni statut et reste réversible', function () {
    $geo = preparerDivisionsCongo();

    // Une vraie école NTanova déjà visitée et géolocalisée à Pointe-Noire
    $ecoleExistante = Institution::create(['name' => 'CEG Antoine Banthoud', 'kind' => 'publique']);
    $siteExistant = Campus::factory()->publiee()->create([
        'institution_id' => $ecoleExistante->id,
        'public_number' => 638570,
        'public_slug' => 'ceg-antoine-banthoud',
        'division_id' => $geo['loandjili']->id,
        'department' => 'Pointe-Noire',
        'city' => 'Pointe-Noire',
        'district' => 'Loandjili',
        'latitude' => -4.775,
        'longitude' => 11.865,
        'position_source' => 'relais',
        'surveyed_at' => now()->subDays(10),
        'updated_at' => now()->subDays(10),
    ]);
    CampusCycle::create(['campus_id' => $siteExistant->id, 'cycle' => 'college']);

    $entrees = [
        // 1. Candidat libre -> exclu
        [
            'code' => 'NIA-00999-CL', 'name' => 'CANDIDATS LIBRES DE DOLISIE',
            'location' => ['departement' => 'Niari', 'arrondissement' => null, 'circonscription' => null, 'quartier' => null, 'address' => null],
            'type_etablissement' => 'Public', 'zone' => 'Urbaine',
            'cycles' => [['name' => 'Collège', 'accorde' => true, 'fonctionnel' => true]],
        ],
        // 2. Match fort avec site NTanova existant -> lié sans doublon
        [
            'code' => 'PNR-00011-ZR', 'name' => 'CEG ANTOINE BANTHOUD',
            'location' => ['departement' => 'Pointe-Noire', 'arrondissement' => 'Loandjili', 'circonscription' => 'ICEG Pointe-Noire 1', 'quartier' => null, 'address' => null],
            'type_etablissement' => 'Public', 'zone' => 'Urbaine',
            'cycles' => [['name' => 'Collège', 'accorde' => true, 'fonctionnel' => true]],
        ],
        // 3. Cas ambigu à arbitrer -> quarantaine, pas de doublon
        [
            'code' => 'PNR-00043-YP', 'name' => 'AGL INTERNATIONAL',
            'location' => ['departement' => 'Pointe-Noire', 'arrondissement' => null, 'circonscription' => null, 'quartier' => null, 'address' => null],
            'type_etablissement' => 'Non précisé', 'zone' => null,
            'cycles' => [['name' => 'Collège', 'accorde' => true, 'fonctionnel' => true]],
        ],
        // 4. Réserve à vérifier -> quarantaine
        [
            'code' => 'PNR-00088-RV', 'name' => 'COMPLEXE EN RESERVE',
            'location' => ['departement' => 'Pointe-Noire', 'arrondissement' => null, 'circonscription' => null, 'quartier' => null, 'address' => null],
            'type_etablissement' => 'Non précisé', 'zone' => null,
            'cycles' => [['name' => 'Primaire', 'accorde' => true, 'fonctionnel' => true]],
        ],
        // 5. Lycée général dans le Niari sans statut précisé -> importé honnêtement (non_indique, 0 série inventée, 0 GPS)
        [
            'code' => 'NIA-00001-LY', 'name' => 'LYCEE GENERAL DU NIARI',
            'location' => ['departement' => 'Niari', 'arrondissement' => null, 'circonscription' => 'ILEG - Zone II', 'quartier' => null, 'address' => null],
            'type_etablissement' => 'Non précisé', 'zone' => null,
            'cycles' => [
                ['name' => 'Préscolaire', 'accorde' => true, 'fonctionnel' => true],
                ['name' => 'Lycée', 'accorde' => true, 'fonctionnel' => true],
            ],
        ],
        // 6. École primaire privée dans la Lékoumou (orthographe sans accent « Lekoumou » normalisée vers « Lékoumou »)
        [
            'code' => 'LEK-00002-EP', 'name' => 'ECOLE PRIVEE ESPOIR SIBITI',
            'location' => ['departement' => 'Lekoumou', 'arrondissement' => null, 'circonscription' => null, 'quartier' => null, 'address' => null],
            'type_etablissement' => 'Privé', 'zone' => null,
            'cycles' => [['name' => 'Primaire', 'accorde' => true, 'fonctionnel' => true]],
        ],
    ];

    [$dir, $json, $corr, $class] = ecrireJeuMeppsaTemporaire(
        $entrees,
        [
            ['ntanova' => 'CEG Antoine Banthoud · 638570', 'classe' => 'Nom intégral', 'code' => 'PNR-00011-ZR', 'ministere' => 'CEG ANTOINE BANTHOUD'],
            ['ntanova' => 'Agl-International SCHOOL · 766383', 'classe' => 'À arbitrer', 'code' => 'PNR-00043-YP', 'ministere' => 'AGL INTERNATIONAL'],
        ],
        [
            ['code' => 'PNR-00088-RV', 'nom' => 'COMPLEXE EN RESERVE', 'departement' => 'Pointe-Noire', 'classe' => 'Relevé ou retrait à vérifier'],
        ],
    );

    try {
        // 1. Essai à blanc : aucune écriture en base
        expect(Artisan::call('referentiel:importer-meppsa', [
            'fichier' => $json, '--correspondances' => $corr, '--classification' => $class,
        ]))->toBe(0);
        expect(Campus::count())->toBe(1)
            ->and(ExternalRegistryEntry::count())->toBe(0);

        // 2. Import réel + rejeu idempotent
        foreach ([1, 2] as $passe) {
            expect(Artisan::call('referentiel:importer-meppsa', [
                'fichier' => $json, '--correspondances' => $corr, '--classification' => $class, '--ecrire' => true,
            ]))->toBe(0);
            expect(Campus::count())->toBe(3)
                ->and(Institution::count())->toBe(3)
                ->and(ExternalRegistryEntry::count())->toBe(6)
                ->and(CampusExternalLink::count())->toBe(3);
        }

        // Vérifications strictes sur chaque catégorie
        expect(ExternalRegistryEntry::where('external_code', 'NIA-00999-CL')->value('status'))->toBe('exclu_candidat_libre')
            ->and(ExternalRegistryEntry::where('external_code', 'PNR-00011-ZR')->value('status'))->toBe('lie')
            ->and(ExternalRegistryEntry::where('external_code', 'PNR-00011-ZR')->value('campus_id'))->toBe($siteExistant->id)
            ->and(ExternalRegistryEntry::where('external_code', 'PNR-00043-YP')->value('status'))->toBe('a_arbitrer')
            ->and(ExternalRegistryEntry::where('external_code', 'PNR-00088-RV')->value('status'))->toBe('a_arbitrer');

        $lycee = Campus::where('registry_source', 'meppsa')->where('department', 'Niari')->sole();
        expect($lycee->city)->toBeNull()
            ->and($lycee->latitude)->toBeNull()
            ->and($lycee->longitude)->toBeNull()
            ->and($lycee->institution->kind)->toBe('non_indique')
            ->and($lycee->cycles()->pluck('cycle')->sort()->values()->all())->toBe(['lycee', 'maternelle'])
            ->and(CampusProgram::where('campus_id', $lycee->id)->count())->toBe(0);

        $ecoleLek = Campus::where('registry_source', 'meppsa')->where('department', 'Lékoumou')->sole();
        expect($ecoleLek->institution->kind)->toBe('privee');

        // 3. Tri par preuve : l'école NTanova visitée passe avant les fiches MEPPSA pourtant plus récentes
        $this->get('/ecoles/')
            ->assertOk()
            ->assertSeeTextInOrder(['CEG Antoine Banthoud', 'LYCEE GENERAL DU NIARI'])
            ->assertSeeText('Référencée · position à relever');

        // 4. Filtre strict Série C ne retourne pas le lycée MEPPSA (aucune série inventée)
        $this->get('/ecoles/?serie=c')
            ->assertOk()
            ->assertDontSeeText('LYCEE GENERAL DU NIARI');

        // 5. Filtre département + page département + page lycée honnête + accueil avec Niari et Lékoumou
        $this->get('/ecoles/?departement=Niari')
            ->assertOk()
            ->assertSeeText('LYCEE GENERAL DU NIARI')
            ->assertDontSeeText('CEG Antoine Banthoud');

        $this->get('/ecoles/niari/')
            ->assertOk()
            ->assertSeeText('LYCEE GENERAL DU NIARI');

        $this->get($lycee->adressePublique().'/')
            ->assertOk()
            ->assertSeeText('Lycée d’enseignement général : séries à confirmer auprès de l’établissement (généralement A, C ou D).')
            ->assertSeeText('Établissement référencé depuis l’annuaire général')
            ->assertSeeText('Adresse à confirmer')->assertSee('href="#source"', false)
            ->assertSee('https://annuaire.meppsa.cg/')->assertSee('/#m-corriger');

        DB::enableQueryLog();
        $this->get('/')
            ->assertOk()
            ->assertSee('href="/ecoles/niari/"', false)
            ->assertSee('href="/ecoles/lekoumou/"', false)
            ->assertSee('data-critere="departement"', false);
        expect(DB::getQueryLog())->toHaveCount(3);

        // 6. Retrait propre et réversible : ne touche pas au site NTanova natif
        expect(Artisan::call('referentiel:importer-meppsa', ['--retirer' => true, '--ecrire' => true]))->toBe(0);
        expect(Campus::count())->toBe(1)
            ->and(Campus::sole()->id)->toBe($siteExistant->id)
            ->and(Institution::count())->toBe(1)
            ->and(ExternalRegistryEntry::count())->toBe(0)
            ->and(CampusExternalLink::count())->toBe(0);
    } finally {
        File::deleteDirectory($dir);
    }
});

test('la carte borne horsCarte à 40 fiches tout en renvoyant horsCarteTotal exact', function () {
    Campus::factory()->publiee()->create([
        'public_number' => 750001, 'public_slug' => 'ecole-gps',
        'latitude' => -4.78, 'longitude' => 11.86, 'position_source' => 'relais', 'surveyed_at' => now(),
    ]);
    Campus::factory()->publiee()->count(45)->sequence(fn ($s) => [
        'public_number' => 751000 + $s->index,
        'public_slug' => 'meppsa-'.$s->index,
        'department' => 'Niari',
        'city' => null,
        'latitude' => null,
        'longitude' => null,
        'registry_source' => 'meppsa',
    ])->create();

    $reponse = $this->getJson('/carte/ecoles.geojson')->assertOk();
    expect($reponse->json('features'))->toHaveCount(1)
        ->and($reponse->json('horsCarte'))->toHaveCount(CarteController::MAX_HORS_CARTE)
        ->and($reponse->json('horsCarteTotal'))->toBe(45)
        ->and($reponse->json('total'))->toBe(46);
});
