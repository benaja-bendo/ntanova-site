<?php

use App\Actions\Relais\GererPaieRelais;
use App\Enums\Role;
use App\Http\Middleware\ExigerAdministration;
use App\Http\Middleware\ExigerEssaiScolaire;
use App\Models\AcademicGroup;
use App\Models\AcademicLink;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\Enrollment;
use App\Models\ProgramProposal;
use App\Models\PublicRequest;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\SchoolReport;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as Adresse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concurrence\ConcurrenceTestCase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// Concurrence : base dédiée, sans transaction englobante, vraies connexions (voir ConcurrenceTestCase).
pest()->extend(ConcurrenceTestCase::class)
    ->group('concurrence')
    ->in('Concurrence');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Exécute un geste que la base doit refuser, dans un point de sauvegarde :
 * la transaction du test reste utilisable pour la suite.
 */
function refuseParLaBase(Closure $geste): void
{
    expect(fn () => DB::transaction($geste))->toThrow(QueryException::class);
}

/**
 * Un compte confirmé qui porte le rôle global « administrateur » (le second facteur ne compte que pour les routes).
 */
function compteAdministrateur(): User
{
    Spatie\Permission\Models\Role::findOrCreate(Role::Administrateur->value, 'web');

    return tap(User::factory()->create(), fn (User $compte) => $compte->assignRole(Role::Administrateur));
}

/**
 * Lance `reprise:supabase` et rend son code de sortie et son affichage.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function lancerLaReprise(array $options = []): array
{
    $code = Artisan::call('reprise:supabase', $options);

    return [$code, Artisan::output()];
}

/** Disque factice hors d’un dossier synchronisé (iCloud/Desktop peut poser des liens physiques transitoires). */
function copieLocaleDeTest(string $disque = 'copie'): FilesystemAdapter
{
    $racine = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()).'/ntanova-reprise-'.$disque.'-'.getmypid();
    File::deleteDirectory($racine);
    File::ensureDirectoryExists($racine);
    $adaptateur = Storage::build(['driver' => 'local', 'root' => $racine]);
    Storage::set($disque, $adaptateur);

    return $adaptateur;
}

function codeActuel(User $user): string
{
    return app(Google2FA::class)->getCurrentOtp(decrypt($user->two_factor_secret));
}

/** @return array<string, array{compte: mixed, a: int}> */
function preuveDeSecondFacteur(User $user): array
{
    return [ExigerAdministration::CLE_SESSION => ['compte' => $user->getKey(), 'a' => now()->timestamp, 'version' => $user->authVersion()]];
}

/** Fonction interne active et second facteur, sur un compte fictif. */
function agentInterne(string $role = 'administrateur'): User
{
    Role::from($role)->preparer();

    return tap(User::factory()->withTwoFactor()->create(), fn (User $user) => $user->assignRole($role));
}

/**
 * Donner ou retirer un accès, en deux temps comme à l'écran : envoyer, lire la page de relecture, confirmer.
 * Rend la réponse du premier envoi quand il est refusé avant toute relecture.
 *
 * @param  array<string, mixed>  $champs
 */
function relireEtConfirmer(string $adresse, array $champs): TestResponse
{
    $reponse = test()->post($adresse, $champs);
    if (! str_contains((string) $reponse->headers->get('Location'), '/relire/')) {
        return $reponse;
    }
    $formulaire = HTMLDocument::createFromString(test()->get($reponse->headers->get('Location'))->assertOk()->getContent(), LIBXML_NOERROR)
        ->querySelector('main form[method="post"]');

    return test()->post($formulaire->getAttribute('action'), ['relecture' => $formulaire->querySelector('input[name="relecture"]')->getAttribute('value')]);
}

function activerEssaiScolaire(string ...$services): void
{
    config(['scolarite.fictif' => true, 'scolarite.etudiant' => true]);
    foreach ($services as $service) {
        config(['scolarite.'.$service => true]);
    }
}

/** @return array{site:Campus,direction:SchoolMembership,inscription:Enrollment,etudiant:User,lien:AcademicLink} */
function inscriptionFictive(?Campus $lieu = null, ?User $personne = null, ?SchoolMembership $dir = null, ?AcademicGroup $groupe = null): array
{
    $site = $lieu ?? Campus::factory()->publiee()->create(['label' => 'Centre', 'public_number' => 615932, 'public_slug' => 'les-palmiers']);
    $direction = $dir ?? SchoolMembership::factory()->directeurDuSite($site)->create();
    $groupe ??= AcademicGroup::factory()->for($site)->create();
    $inscription = Enrollment::factory()->for($groupe, 'groupe')->create();
    $etudiant = $personne ?? User::factory()->create();
    $lien = AcademicLink::factory()->for($etudiant)->verifie($inscription, $direction)->create();

    return compact('site', 'direction', 'inscription', 'etudiant', 'lien');
}

/** Un montant tel que l'écran l'écrit : ses espaces ne se coupent jamais. */
function fcfa(string $texte): string
{
    return preg_replace('/(?<=\d) (?=\d{3}(?!\d)|FCFA)/', "\u{A0}", $texte);
}

/** Une photo assez grande pour la page, jamais deux fois la même. */
function creerImageTest(string $nom = 'photo.png', int $largeur = 640, int $hauteur = 480): UploadedFile
{
    $image = imagecreatetruecolor($largeur, $hauteur);
    $vert = imagecolorallocate($image, 36, 98, 72);
    imagefill($image, 0, 0, $vert);
    foreach (range(0, 5) as $bande) {
        imagefilledrectangle($image, 0, $bande * 60, $largeur, $bande * 60 + 30, imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
    }
    $chemin = tempnam(sys_get_temp_dir(), 'nt_img_').'.png';
    imagepng($image, $chemin);
    unset($image);

    return new UploadedFile($chemin, $nom, 'image/png', null, true);
}

/** Ce que le formulaire ou l'aperçu d'une formation a scellé, à renvoyer au geste suivant. */
function preuveDeFormation(TestResponse $reponse): string
{
    $document = HTMLDocument::createFromString($reponse->assertOk()->getContent(), LIBXML_NOERROR);

    return $document->querySelector('input[name="preuve"]')->getAttribute('value');
}

/**
 * Chaque page qui demande un compte, école et administration, avec une école fictive et de quoi la remplir.
 *
 * @return list<array{nom: string, adresse: string, personne: User, interne: bool}>
 */
function pagesPrivees(): array
{
    $site = Campus::factory()->publiee()->create(['label' => 'Centre', 'public_number' => 710004, 'public_slug' => 'les-palmiers']);
    $mandat = SchoolMembership::factory()->directeurEtablissement($site->institution)->create();
    $compte = $mandat->user;
    $famille = User::factory()->create();
    $agent = agentInterne();
    CampusCycle::factory()->for($site)->create();
    $formation = CampusProgram::factory()->for($site)->create(['sessions' => [['code' => 'soir', 'title' => 'Groupe du soir', 'days' => [2], 'starts_at' => '18:30', 'ends_at' => '20:00', 'status' => 'inscriptions_ouvertes']]]);
    $demande = ProgramProposal::factory()->create([
        'campus_id' => $site->id, 'author_id' => $agent->id, 'membership_id' => null, 'membership_revision' => null, 'confirmed_by' => null,
        'payload' => null, 'proposed_at' => null, 'missing' => 'offre', 'status' => 'recue',
        'evidence' => ['question' => 'Quels cours ?', 'origine' => 'relecture', 'contact' => today()->toDateString(), 'canal' => 'appel', 'recu' => today()->toDateString(), 'reponse' => 'Anglais'],
    ]);
    $question = SchoolEnquiry::factory()->pourSite($site)->create(['user_id' => $famille->id]);

    $relais = agentInterne('relais');
    app(GererPaieRelais::class)->ajouterGain($agent, ['relay_id' => $relais->id, 'amount_xaf' => 1500, 'earned_on' => '2026-01-05', 'reason' => 'Travail fictif']);

    $commun = ['site' => $site->id, 'numero' => $site->public_number, 'mandat' => $mandat->id, 'ecole' => $site->institution_id,
        'membre' => SchoolMembership::factory()->gestionnaire($site)->create()->id];
    $preparations = [
        ['operation' => 'creer'], ['operation' => 'ajouter_groupe', 'formation' => $formation->id],
        ['operation' => 'corriger', 'formation' => $formation->id], ['operation' => 'retirer', 'formation' => $formation->id],
        ['operation' => 'modifier_groupe', 'formation' => $formation->id, 'groupe' => 'soir'], ['operation' => 'retirer_groupe', 'formation' => $formation->id, 'groupe' => 'soir'],
    ];
    $variantes = [
        'admin.groupe' => array_map(fn ($groupe) => compact('groupe'), ['relais', 'publications', 'acces', 'plus']),
        'admin.messages.detail' => [['reference' => PublicRequest::factory()->create()->getKey()]],
        'admin.signalements.examiner' => [['id' => SchoolReport::factory()->create()->id]],
        'admin.relais.voir' => [['compte' => $relais->id]],
        'admin.utilisateurs.voir' => [['compte' => $relais->id], ['compte' => $compte->id]],
        'aide.assistance.consulter' => [['id' => AccessCase::factory()->create()->id]],
        'aide.acces.consulter' => [['id' => AccessCase::factory()->create(['queue' => 'acces'])->id]],
        'promoteur.voir' => [['titre' => SchoolOwnership::factory()->for($site->institution)->for($compte)->create()->id]],
        'dialogue.lire' => [['id' => $question->id]],
        'ecole.page.questions.lire' => [['id' => $question->id]],
        'ecole.dialogue.lire' => [['id' => $question->id]],
        'admin.formations.completer' => [['demande' => $demande->id]],
        'admin.formations.preparer' => $preparations,
        'ecole.page.formations.preparer' => $preparations,
        'ecole.formations.preparer' => $preparations,
        'ecole.page.accords.index' => [['rubrique' => 'telephone'], ['rubrique' => 'frais']],
        'accords.index' => [['rubrique' => 'telephone'], ['rubrique' => 'frais']],
        'admin.accords.site' => [['rubrique' => 'telephone'], ['rubrique' => 'frais']],
        'admin.rubriques.site' => array_map(fn ($rubrique) => compact('rubrique'), array_keys(CampusSectionProposal::RUBRIQUES)),
        'ecole.rubriques.site' => array_map(fn ($rubrique) => compact('rubrique'), array_keys(CampusSectionProposal::RUBRIQUES)),
        'ecole.page.rubrique' => array_map(fn ($slug) => compact('slug'), array_values(CampusSectionProposal::SLUGS)),
    ];
    // Un fichier n'est pas une page, un lien de courrier renvoie ailleurs ; l'application du relais a sa propre vérification. Une relecture naît d'un geste.
    $sansPage = ['admin.relire', 'promoteur.relire', 'mon-compte.adresse.confirmer', 'admin.paie.index', 'admin.signalements.photo', 'admin.catalogue.photo', 'admin.catalogue.photo.cachee', 'admin.rubriques.apercu', 'ecole.page.rubrique.apercu', 'ecole.rubriques.apercu',
        'ecole.page.proposee.photo', 'ecole.ma-page.proposee.photo', 'ecole.page.ancien-ma-page', 'relais'];

    $liste = [];
    $pages = collect(Route::getRoutes()->getRoutesByMethod()['GET'])
        ->filter(fn (Adresse $page) => in_array('auth', $page->gatherMiddleware(), true) && ! in_array($page->getName(), $sansPage, true))
        ->reject(fn (Adresse $page) => str_contains(implode(' ', $page->gatherMiddleware()), ExigerEssaiScolaire::class));
    foreach ($pages as $page) {
        $interne = str_starts_with($page->uri(), 'admin');
        $personne = match (true) {
            $interne => $agent,
            in_array($page->getName(), ['dialogue.ecrire', 'dialogue.lire'], true) => $famille,
            default => $compte,
        };
        foreach ($variantes[$page->getName()] ?? [[]] as $variante) {
            $liste[] = ['nom' => trim($page->getName().' '.implode(' ', $variante)), 'personne' => $personne, 'interne' => $interne,
                'adresse' => route($page->getName(), array_intersect_key($commun + $variante, array_flip($page->parameterNames())))];
        }
    }

    return $liste;
}

function ouvrirEnInterne(User $agent, string $url): TestResponse
{
    return test()->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get($url);
}
