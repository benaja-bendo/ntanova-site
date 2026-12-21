<?php

use App\Actions\Messages\Deposer;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\PublicRequest;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['contributions.ouvertes' => true]);
});

function contenuDemande(string $nature = 'contact', ?string $numero = null): array
{
    return array_filter([
        'envoi' => Deposer::cle($nature, $numero), 'nature' => $nature, 'revision' => 1,
        'origine' => 'direct', 'reponse' => 'non', 'fiche' => $numero,
    ]);
}

it('affiche anonymement les formulaires accessibles sans script ni réponse présélectionnée', function (string $url, array $champs) {
    $reponse = $this->get($url)->assertOk()->assertSee('name="_token"', false)
        ->assertSee('name="envoi"', false)->assertSee('name="reponse"', false)
        ->assertDontSee(' checked', false)->assertDontSee('name="password"', false);
    foreach ($champs as $champ) {
        $reponse->assertSee('name="'.$champ.'"', false);
    }
    $this->assertDatabaseCount('public_requests', 0);
})->with([
    ['/contact/', ['sujet', 'message']], ['/contact/liaison/', ['code', 'message']],
    ['/contribuer/?type=manque', ['nomEcole', 'ville', 'repere', 'niveaux[]']],
    ['/contribuer/?type=erreur', ['nomEcole', 'information', 'correction']],
    ['/contribuer/?type=retrait', ['nomEcole', 'aRetirer', 'precision']],
]);

it('passe de la fiche publique à une demande sans exposer de clé interne ni de numéro privé', function () {
    $ecole = Institution::factory()->create(['name' => 'Académie fictive']);
    $site = Campus::factory()->publiee()->for($ecole)->create([
        'public_slug' => 'test', 'public_number' => 812361, 'city' => 'Ville imaginaire', 'signboard_phone' => '242000000000',
    ]);
    $this->get('/contact/fiche/812361/?motif=frais&depuis=fiche')->assertOk()
        ->assertSeeText(['Académie fictive', 'Ville imaginaire', 'Confirmer les frais'])
        ->assertSee('name="fiche" value="812361"', false)->assertDontSee([$site->id, $ecole->id, '242000000000']);
    $this->get('/contribuer/fiche/812361.json')->assertOk()->assertHeader('X-Robots-Tag', 'noindex')
        ->assertExactJson(['numero' => '812361', 'nom' => 'Académie fictive', 'lieu' => 'Ville imaginaire', 'lien' => $site->adressePublique().'/']);
    $this->get('/contribuer/?ecole=812361')->assertOk()->assertSee('type=erreur')->assertSee('type=retrait');
    $prospect = $this->get('/contribuer/?type=erreur&ecole=812361')->assertOk()
        ->assertSeeText('Académie fictive')->assertDontSee('name="nomEcole"', false);
    $this->post('/contribuer', [
        ...contenuDemande('erreur', '812361'), 'envoi' => $prospect->viewData('cle'),
        'information' => 'adresse', 'correction' => 'Changement de portail',
    ])->assertOk()->assertSee('A-')->assertDontSee('Changement de portail');
    expect(PublicRequest::query()->sole()->campus_id)->toBe($site->id);
    $site->delete();
    $this->get('/contact/fiche/812361/')->assertNotFound();
    $this->get('/contribuer/fiche/812361.json')->assertNotFound();
    $this->get('/contribuer/?type=erreur&ecole=812361')->assertNotFound();
    $this->post('/contact', [...contenuDemande('contact', '812361'), 'message' => 'Question fictive'])
        ->assertConflict()->assertSee('plus disponible')->assertDontSee('Académie fictive');
    $this->assertDatabaseCount('public_requests', 1);
});

it('ignore les paramètres hors liste, les textes et le code de liaison dans l’adresse', function () {
    $this->get('/contact/?sujet[]=outils&motif[]=liaison&depuis[]=pied&ecole[]=812361&message=CACHE')->assertOk()->assertDontSee('CACHE');
    $this->get('/contact/liaison/?code=0397&message=CACHE')->assertOk()->assertDontSee(['0397', 'CACHE']);
    $this->get('/contribuer/?type[]=erreur&depuis=interdit')->assertOk()->assertDontSee('interdit');
    $this->post('/contact', [...contenuDemande(), 'motif' => 'liaison', 'code' => '037', 'message' => 'Question'])->assertUnprocessable();
    $this->post('/contact', [...contenuDemande(), 'motif' => 'liaison', 'code' => '0397', 'message' => 'Question'])
        ->assertOk()->assertDontSee('0397');
    expect(PublicRequest::query()->sole()->contenu()['code'])->toBe('0397');
});

it('dépose un message chiffré sans session de saisie et ne réaffiche que la référence', function () {
    $page = $this->get('/contact/?sujet=outils&motif=raconter')->assertOk()->assertSee('value="outils" selected', false);
    $donnees = [
        ...contenuDemande(), 'envoi' => $page->viewData('cle'), 'motif' => 'raconter',
        'message' => "  Titre\r\nSecond \u{202e}détail ", 'reponse' => 'whatsapp', 'coordonnee' => '06 000 00 00',
        'nomPersonne' => 'Nom fictif', 'correction' => 'autre nature', 'code' => '0123',
    ];
    $recu = $this->post('/contact', $donnees)->assertOk()->assertDontSee(['Titre', 'détail', '000000', 'Nom fictif'])
        ->assertSessionMissing('_old_input')->assertHeader('X-Robots-Tag', 'noindex');
    $demande = PublicRequest::query()->sole();
    $recu->assertSee($demande->id);
    expect($demande->contenu())->toBe([
        'coordonnee' => '242060000000', 'message' => "Titre\nSecond détail", 'motif' => 'raconter',
        'nomPersonne' => 'Nom fictif', 'origine' => 'direct', 'reponse' => 'whatsapp',
    ]);
    expect($demande->toArray())->not->toHaveKeys(['versions', 'key_hash', 'handling']);
    $brut = DB::table('public_requests')->sole();
    expect($brut->versions)->not->toContain('Titre', 'Nom fictif', '242060000000');
    expect($brut->key_hash)->not->toBe($donnees['envoi']);
    $this->post('/contact', $donnees)->assertOk()->assertSee($demande->id)->assertSee('déjà enregistré');
    $this->assertDatabaseCount('public_requests', 1);
});

it('permet une proposition d’école sans contact et retire toute coordonnée non demandée', function () {
    $this->post('/contribuer', [
        ...contenuDemande('absente'), 'nomEcole' => 'Lycée fictif', 'ville' => 'Localité fictive',
        'niveaux' => ['S', 'P'], 'deLEcole' => '1', 'coordonnee' => 'ignore@exemple.test',
    ])->assertOk()->assertSee('A-')->assertDontSee('ignore@exemple.test');
    $demande = PublicRequest::query()->sole();
    expect($demande->contenu())->toMatchArray(['deLEcole' => true, 'niveaux' => ['P', 'S']])->not->toHaveKey('coordonnee');
    expect($demande->reply_state)->toBe('non_demandee');
});

it('préserve la saisie échappée sur erreur et exige un canal valide pour tout retrait', function () {
    $donnees = [...contenuDemande('retrait'), 'nomEcole' => 'École fictive', 'aRetirer' => 'photo', 'precision' => '<script>texte</script>'];
    $this->post('/contribuer', $donnees)->assertUnprocessable()->assertSee('&lt;script&gt;texte', false)
        ->assertDontSee('<script>texte', false)->assertSessionMissing('_old_input')->assertDontSee('value="non"', false);
    $this->post('/contribuer', [...$donnees, 'reponse' => 'email', 'coordonnee' => 'erreur'])->assertUnprocessable()->assertSee('Vérifiez votre adresse');
    $this->post('/contribuer', [...$donnees, 'reponse' => 'whatsapp', 'coordonnee' => '+00'])->assertUnprocessable();
    $this->assertDatabaseCount('public_requests', 0);
    $this->post('/contribuer', [...$donnees, 'reponse' => 'email', 'coordonnee' => 'contact@exemple.test'])
        ->assertOk()->assertSee('R-')->assertDontSee('contact@exemple.test');
    expect(PublicRequest::query()->sole()->reply_state)->toBe('a_faire');
});

it('refuse une saisie hors limites ou de forme inattendue', function (string $nature, array $champs) {
    $this->post($nature === 'contact' ? '/contact' : '/contribuer', [...contenuDemande($nature), ...$champs])->assertUnprocessable();
    $this->assertDatabaseCount('public_requests', 0);
})->with([
    ['contact', ['message' => str_repeat('à', 2001)]],
    ['contact', ['message' => ['vide']]],
    ['contact', ['message' => 'Question', 'reponse' => 'inconnu']],
    ['contact', ['message' => 'Question', 'sujet' => ['autre']]],
    ['contact', ['message' => 'Question', 'origine' => 'autre']],
    ['contact', ['message' => 'Question', 'fiche' => 'impossible']],
    ['absente', ['nomEcole' => 'Nom', 'ville' => 'Ville', 'niveaux' => ['P', 'P']]],
    ['absente', ['nomEcole' => 'Nom', 'ville' => 'Ville', 'niveaux' => [['X']]]],
    ['erreur', ['information' => 'nom', 'correction' => 'Nouveau nom']],
    ['retrait', ['aRetirer' => 'fiche', 'reponse' => 'email', 'coordonnee' => 'exemple@exemple.test']],
]);

it('permet de fermer les envois sans perdre les canaux configurés et sans ouvrir de demande', function () {
    config(['contributions.ouvertes' => false, 'contributions.courriel' => 'contact@exemple.test', 'contributions.whatsapp' => '+242 00 000 00 00']);
    $this->get('/contact/')->assertOk()->assertSee('mailto:contact@exemple.test')->assertSee('https://wa.me/242000000000')
        ->assertDontSee('name="envoi"', false);
    $this->get('/contribuer/')->assertOk()->assertHeader('X-Robots-Tag', 'noindex')->assertSee('mailto:contact@exemple.test');
    $this->post('/contact', [...contenuDemande(), 'message' => 'Refus'])->assertServiceUnavailable();
    $this->assertDatabaseCount('public_requests', 0);
});
