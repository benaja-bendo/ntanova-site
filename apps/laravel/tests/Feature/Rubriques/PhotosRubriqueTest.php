<?php

use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->site = Campus::factory()->publiee()->create(['public_slug' => 'centre-test', 'public_number' => 610001, 'label' => 'Site Principal']);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
});

test('cycle complet photo : proposition, aperçu privé, précision, approbation, publication, remplacement et retrait', function () {
    $decideur = agentInterne('decideur');
    $publier = agentInterne('publication');

    $this->actingAs($this->mandat->user);
    $this->get(route('ecole.page.espace', $this->site->public_number))
        ->assertOk()
        ->assertSee(route('ecole.page.rubrique', [$this->site->public_number, 'photos-et-logo']));

    $this->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'photos']), [
        'kind' => 'cover',
        'subject' => 'batiment',
        'caption' => 'Façade rénovée',
        'alt_text' => 'Bâtiment principal',
        'source' => 'Téléphone du secrétariat',
        'controle_personnes' => '1',
        'fichier' => creerImageTest(),
    ])->assertRedirect(route('ecole.page.rubrique', [$this->site->public_number, 'photos-et-logo']));

    $item = CampusSectionProposal::sole();
    expect($item->section)->toBe('photos')
        ->and($item->status)->toBe('envoyee')
        ->and($item->payload['apres']['kind'])->toBe('cover');
    $this->assertDatabaseCount('campus_media', 0);

    // Aperçu privé accessible à l'école et à l'admin, jamais à un tiers
    $this->get(route('ecole.rubriques.apercu', [$this->mandat, $this->site, $item]))->assertOk();
    $this->actingAs(User::factory()->create())
        ->get(route('ecole.rubriques.apercu', [$this->mandat, $this->site, $item]))->assertNotFound();

    // Précision demandée par l'admin puis réponse confirmée par l'école
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur));
    $this->get(route('admin.rubriques.apercu', [$this->site, $item]))->assertOk();
    $this->post(route('admin.rubriques.agir', [$this->site, $item]), [
        'geste' => 'preciser', 'revision' => 1, 'message' => 'Confirmez-vous que la cour est bien celle du site principal ?',
    ])->assertRedirect();
    expect($item->refresh()->status)->toBe('precision');

    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.agir', [$this->mandat, $this->site, $item]), [
            'geste' => 'repondre', 'revision' => 2, 'message' => 'Oui, entrée principale.', 'confirmation' => '1',
        ])->assertRedirect();
    expect($item->refresh()->status)->toBe('envoyee');

    // Approbation et publication par des agents distincts
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 3])
        ->assertRedirect();
    expect($item->refresh()->status)->toBe('acceptee');

    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => 4])
        ->assertRedirect();
    expect($item->refresh()->status)->toBe('diffusee');

    $media = CampusMedia::sole();
    expect($media->kind)->toBe('cover')->and($media->campus_id)->toBe($this->site->id)->and($media->retired_at)->toBeNull();
    $this->get(route('annuaire.media', [$this->site->public_number, $media->public_code, 'apercu']))->assertOk();
    $this->get($this->site->adressePublique().'/')->assertOk()->assertSeeText('Façade rénovée');

    // Remplacement de couverture : l'ancienne est retirée automatiquement
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'photos']), [
            'kind' => 'cover', 'subject' => 'cour', 'caption' => 'Nouvelle cour', 'controle_personnes' => '1', 'fichier' => creerImageTest('cour.png'),
        ])->assertRedirect();
    $deuxieme = CampusSectionProposal::query()->whereKeyNot($item->id)->sole();
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $deuxieme]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $deuxieme]), ['revision' => 2])->assertRedirect();

    expect($media->refresh()->retired_at)->not->toBeNull();
    $this->get(route('annuaire.media', [$this->site->public_number, $media->public_code, 'apercu']))->assertNotFound();

    $nouvelle = CampusMedia::query()->actifs()->sole();
    expect($nouvelle->caption)->toBe('Nouvelle cour');

    // Retrait explicite de la photo active
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.retirer', [$this->mandat, $this->site, 'photos']), ['cible' => $nouvelle->id])
        ->assertRedirect();
    $retrait = CampusSectionProposal::query()->where('operation', 'retirer')->sole();
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $retrait]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $retrait]), ['revision' => 2])->assertRedirect();

    expect($nouvelle->refresh()->retired_at)->not->toBeNull();
    $this->get(route('annuaire.media', [$this->site->public_number, $nouvelle->public_code, 'apercu']))->assertNotFound();
    $this->get($this->site->adressePublique().'/')->assertOk()->assertDontSeeText('Nouvelle cour');
});

test('un gestionnaire de page ne peut pas proposer de logo commun, un directeur oui', function () {
    $gestionnaire = SchoolMembership::factory()->gestionnaire($this->site)->create();
    $this->actingAs($gestionnaire->user)
        ->post(route('ecole.rubriques.enregistrer', [$gestionnaire, $this->site, 'photos']), [
            'kind' => 'logo', 'controle_personnes' => '1', 'fichier' => creerImageTest('logo.png'),
        ])->assertForbidden();
    expect(Storage::disk('local')->allFiles('media/propositions'))->toBeEmpty();

    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'photos']), [
            'kind' => 'logo', 'controle_personnes' => '1', 'fichier' => creerImageTest('logo.png'),
        ])->assertRedirect();
    $item = CampusSectionProposal::sole();
    $decideur = agentInterne('decideur');
    $publier = agentInterne('publication');
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => 2])->assertRedirect();

    $logo = CampusMedia::sole();
    expect($logo->kind)->toBe('logo')
        ->and($logo->institution_id)->toBe($this->site->institution_id)
        ->and($logo->campus_id)->toBeNull();
});

test('refus et validation des photos : fichiers nettoyés, contrôle obligatoire, limite galerie', function () {
    $this->actingAs($this->mandat->user);
    // Sans case contrôle personnes
    $this->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'photos']), [
        'kind' => 'gallery', 'fichier' => creerImageTest(),
    ])->assertSessionHasErrors('controle_personnes');

    // Rien n'est choisi d'avance : une photo de classe ne part pas comme logo.
    $this->get(route('ecole.page.rubrique', [$this->site->public_number, 'photos-et-logo']))->assertOk()
        ->assertSeeInOrder(['name="kind"', '<option value="">Choisir</option>', 'Logo de l’établissement'], false);
    $this->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'photos']), [
        'controle_personnes' => '1', 'fichier' => creerImageTest(),
    ])->assertSessionHasErrors(['kind' => 'Il manque l’emplacement de cette photo.']);

    // Fichier invalide (non image)
    $this->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'photos']), [
        'kind' => 'gallery', 'controle_personnes' => '1',
        'fichier' => UploadedFile::fake()->createWithContent('faux.png', '<svg></svg>'),
    ])->assertSessionHasErrors('fichier');

    // Proposition puis refus -> fichiers temporaires supprimés
    $this->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'photos']), [
        'kind' => 'gallery', 'controle_personnes' => '1', 'fichier' => creerImageTest(),
    ])->assertRedirect();
    $item = CampusSectionProposal::sole();
    $chemin = $item->payload['fichier']['storage_path'];
    expect(Storage::disk('local')->exists($chemin))->toBeTrue();

    $decideur = agentInterne('decideur');
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'refuser', 'revision' => 1, 'message' => 'Visage visible'])
        ->assertRedirect();
    expect($item->refresh()->status)->toBe('refusee')
        ->and(Storage::disk('local')->exists($chemin))->toBeFalse();

    // Limite de 12 photos en galerie
    CampusMedia::factory()->count(12)->for($this->site)->create(['kind' => 'gallery']);
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'photos']), [
            'kind' => 'gallery', 'controle_personnes' => '1', 'fichier' => creerImageTest(),
        ])->assertSessionHasErrors('kind');
});

test('une photo en attente ne s’ouvre que pour son école et NTanova, puis disparaît si elle est refusée ou retirée', function (string $fin) {
    $this->actingAs($this->mandat->user)->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'photos']), [
        'kind' => 'gallery', 'controle_personnes' => '1', 'fichier' => creerImageTest(),
    ])->assertSessionHasNoErrors();
    $item = CampusSectionProposal::sole();
    $adresse = route('ecole.page.rubrique.apercu', [$this->site->public_number, $item]);
    $this->get($adresse)->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('Cache-Control', 'no-store, private');

    // Une autre école, avec ses propres droits : ni par l'adresse de cette école, ni en passant par la sienne.
    $autreSite = Campus::factory()->publiee()->create(['public_slug' => 'autre-ecole', 'public_number' => 610002]);
    $autre = SchoolMembership::factory()->directeurDuSite($autreSite)->create();
    $this->actingAs($autre->user)->get($adresse)->assertNotFound();
    $this->get(route('ecole.page.rubrique.apercu', [$autreSite->public_number, $item]))->assertNotFound();
    $this->get(route('ecole.rubriques.apercu', [$autre, $autreSite, $item]))->assertNotFound();
    $this->get(route('ecole.rubriques.apercu', [$this->mandat, $this->site, $item]))->assertNotFound();

    // Sans compte : ni l'aperçu, ni une adresse publique devinée.
    auth()->logout();
    $this->get($adresse)->assertRedirect(route('login'));
    $cle = basename($item->payload['fichier']['storage_path'], '.webp');
    $this->get('/medias/'.$this->site->public_number.'/'.$cle.'/apercu.webp')->assertNotFound();

    if ($fin === 'refusée') {
        $decideur = agentInterne('decideur');
        $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
            ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'refuser', 'revision' => 1, 'message' => 'Visage visible']);
    } else {
        $this->actingAs($this->mandat->user)
            ->post(route('ecole.rubriques.agir', [$this->mandat, $this->site, $item]), ['geste' => 'annuler', 'revision' => 1]);
    }
    expect($item->refresh()->status)->toBe($fin === 'refusée' ? 'refusee' : 'retiree');
    $this->actingAs($this->mandat->user)->get($adresse)->assertNotFound();
})->with(['refusée', 'retirée']);

test('un fichier refusé dit quoi choisir et garde le reste du formulaire', function (Closure $fichier, string $message) {
    // Le poids annoncé ne dépasse jamais ce que le serveur accepte.
    $message = str_replace('{poids}', ContenuRubrique::photoMo().' Mo', $message);
    $this->actingAs($this->mandat->user)->followingRedirects()->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'photos']), [
        'kind' => 'gallery', 'subject' => 'cour', 'caption' => 'La cour', 'alt_text' => 'Cour ombragée', 'source' => 'Téléphone du secrétariat',
        'controle_personnes' => '1', 'fichier' => $fichier(),
    ])->assertOk()->assertSeeTextInOrder(['Photos et logo', $message, 'Ajouter ou mettre à jour', $message, 'Légende'])
        ->assertSee(['value="La cour"', 'value="Cour ombragée"', 'value="Téléphone du secrétariat"', '<option value="gallery" selected>', '<option value="cour" selected>'], false);
    expect(CampusSectionProposal::count())->toBe(0);
})->with([
    'un document' => [fn () => UploadedFile::fake()->create('bulletin.pdf', 40, 'application/pdf'), 'Ce fichier n’est pas une photo : il faut une image JPEG, PNG ou WebP.'],
    'une photo trop lourde' => [fn () => UploadedFile::fake()->create('cour.jpg', 1024 * ContenuRubrique::photoMo() + 1, 'image/jpeg'), 'Cette photo est trop lourde : il faut une image de {poids} au plus.'],
    'une photo coupée par le serveur' => [fn () => new UploadedFile(creerImageTest()->getPathname(), 'cour.png', 'image/png', UPLOAD_ERR_INI_SIZE, true), 'La photo n’est pas arrivée en entier : il faut l’ajouter de nouveau, {poids} au plus.'],
    'une photo abîmée' => [fn () => UploadedFile::fake()->create('cour.jpg', 40, 'image/jpeg'), 'Cette photo est abîmée ou trop grande : il faut une autre photo, ou la même en qualité normale.'],
]);
