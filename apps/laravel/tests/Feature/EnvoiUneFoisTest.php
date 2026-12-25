<?php

use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->create([
        'public_slug' => 'les-manguiers', 'public_number' => 620021, 'label' => null,
    ]);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->interne = function (string $role = 'administrateur'): User {
        $agent = agentInterne($role);
        $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));

        return $agent;
    };
    $this->proposerLeMot = fn (string $texte = 'Bienvenue dans notre école.') => $this->actingAs($this->direction->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->direction, $this->site, 'mot_direction']), [
            'statement_body' => $texte, 'statement_stated_on' => ContenuRubrique::jour(),
        ])->assertSessionHasNoErrors()->assertRedirect();
});

it('ne crée qu’une demande quand l’école envoie deux fois le même texte', function () {
    ($this->proposerLeMot)()->assertSessionHas('status', 'Demande envoyée pour vérification. La page publique reste inchangée avant validation.');
    ($this->proposerLeMot)()->assertSessionHas('status', 'Cette demande était déjà envoyée. Rien n’est parti deux fois.');
    expect(CampusSectionProposal::count())->toBe(1);

    // Un autre texte reste une autre demande.
    ($this->proposerLeMot)('Bienvenue à toutes les familles.');
    expect(CampusSectionProposal::count())->toBe(2);
});

it('n’enregistre qu’une question envoyée deux fois, et le dit', function () {
    $visiteur = User::factory()->create();
    $html = $this->actingAs($visiteur)->get(route('dialogue.ecrire', 620021))->assertOk()->getContent();
    $question = [
        'envoi' => HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('input[name="envoi"]')->getAttribute('value'),
        'sujet' => 'autre', 'question' => 'La cantine ouvre-t-elle ?', 'accord' => '1',
    ];

    $this->post(route('dialogue.envoyer', 620021), $question)
        ->assertSessionHas('status', 'Question envoyée. Si l’établissement répond, vous retrouverez sa réponse ici.');
    $this->post(route('dialogue.envoyer', 620021), $question)
        ->assertSessionHas('status', 'Cette question était déjà envoyée. Rien n’est parti deux fois.');
    expect(SchoolEnquiry::count())->toBe(1);
});

it('ne publie qu’une fois une correction publiée deux fois', function () {
    ($this->proposerLeMot)();
    $item = CampusSectionProposal::query()->sole();
    ($this->interne)('decideur');
    $this->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertSessionHasNoErrors();
    ($this->interne)('publication');
    $publier = fn () => $this->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => 2])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Mise en ligne enregistrée. La page publique se vérifie toute seule dans les cinq minutes.');

    $publier();
    $version = $this->site->refresh()->page_version;
    $publier();
    expect($this->site->refresh()->page_version)->toBe($version);
});

it('après « Approuver », dit que rien n’est encore en ligne et mène au bouton qui publie', function (bool $depuisFile) {
    ($this->proposerLeMot)();
    $item = CampusSectionProposal::query()->sole();
    ($this->interne)();

    $reponse = $this->post(route('admin.rubriques.agir', [$this->site, $item]),
        ['geste' => 'approuver', 'revision' => 1] + ($depuisFile ? ['retour' => 'index'] : []))
        ->assertSessionHas('status', 'Accepté, pas encore en ligne. Il reste à publier : « Publier sur la page publique ».');
    $adresse = $reponse->headers->get('Location');
    expect($adresse)->toEndWith('#publier-'.$item->id);

    $page = HTMLDocument::createFromString($this->get($adresse)->assertOk()->getContent(), LIBXML_NOERROR);
    // La phrase se lit juste avant le bouton, hors du formulaire : au téléphone, lui seul tient au-dessus de la barre.
    expect($page->getElementById('publier-'.$item->id)?->textContent)->toContain('Publier sur la page publique')
        ->and($page->getElementById('publier-'.$item->id)->previousElementSibling?->textContent)->toBe('Accepté, pas encore en ligne.');
})->with(['depuis la fiche' => false, 'depuis la file' => true]);

it('dit ce que chaque geste de suivi a vraiment fait', function () {
    $mot = function (string $texte): CampusSectionProposal {
        ($this->proposerLeMot)($texte);

        return CampusSectionProposal::query()->where('status', 'envoyee')->latest('id')->get()
            ->firstOrFail(fn (CampusSectionProposal $item): bool => $item->payload['apres']['statement_body'] === $texte);
    };
    $agir = fn (CampusSectionProposal $item, string $geste, string $message = '') => $this->post(
        route('admin.rubriques.agir', [$this->site, $item]),
        ['geste' => $geste, 'revision' => $item->refresh()->revision, 'message' => $message],
    )->assertSessionHasNoErrors();
    $ecole = fn (CampusSectionProposal $item, string $geste, array $champs = []) => $this->actingAs($this->direction->user)->post(
        route('ecole.rubriques.agir', [$this->direction, $this->site, $item]),
        $champs + ['geste' => $geste, 'revision' => $item->refresh()->revision],
    )->assertSessionHasNoErrors();

    $premier = $mot('Premier texte.');
    ($this->interne)();
    $agir($premier, 'preciser', 'Quelle année ?')->assertSessionHas('status', 'Demande de précision envoyée. La page publique ne change pas.');
    $ecole($premier, 'repondre', ['message' => 'Cette année.', 'confirmation' => '1'])
        ->assertSessionHas('status', 'Réponse envoyée à NTanova. La page publique ne change pas encore.');
    ($this->interne)();
    $agir($premier, 'refuser', 'Trop long.')->assertSessionHas('status', 'Proposition refusée. La page publique ne change pas.');

    $second = $mot('Second texte.');
    $ecole($second, 'annuler')->assertSessionHas('status', 'C’est retiré. La page publique ne change pas.');
});

it('fait de même pour une formation acceptée', function () {
    $item = ProgramProposal::factory()->create();
    ($this->interne)();

    $adresse = $this->post(route('admin.formations.agir', [$item->campus_id, $item]), ['geste' => 'approuver', 'revision' => 1])
        ->assertSessionHas('status', 'Accepté, pas encore en ligne. Il reste à publier : « Publier sur la page publique ».')
        ->headers->get('Location');
    expect($adresse)->toEndWith('#publier-'.$item->id);
    $page = HTMLDocument::createFromString($this->get($adresse)->assertOk()->getContent(), LIBXML_NOERROR);
    // La phrase se lit juste avant le bouton, hors du formulaire : au téléphone, lui seul tient au-dessus de la barre.
    expect($page->getElementById('publier-'.$item->id)?->textContent)->toContain('Publier sur la page publique')
        ->and($page->getElementById('publier-'.$item->id)->previousElementSibling?->textContent)->toBe('Accepté, pas encore en ligne.');
});

it('fait de même pour des horaires approuvés', function () {
    $item = PageProposal::factory()->create(['shifts' => ['soir']]);
    ($this->interne)();

    $adresse = $this->post(route('admin.relecture.agir', $item), ['geste' => 'approuver', 'revision' => 1])
        ->assertSessionHas('status', 'Accepté, pas encore en ligne. Il reste à publier : « Publier les horaires ».')
        ->headers->get('Location');
    expect($adresse)->toEndWith('#publier-'.$item->id);
    $page = HTMLDocument::createFromString($this->get($adresse)->assertOk()->getContent(), LIBXML_NOERROR);
    expect($page->getElementById('publier-'.$item->id)?->textContent)->toContain('Publier les horaires');
});

it('laisse les écrans de connexion hors de la question avant de quitter, et « Rechercher » sur une ligne', function () {
    foreach (['login', 'register', 'password.request'] as $route) {
        $formulaire = HTMLDocument::createFromString($this->get(route($route))->assertOk()->getContent(), LIBXML_NOERROR)
            ->querySelector('main form');
        expect($formulaire?->hasAttribute('data-sans-garde'))->toBeTrue($route);
    }

    expect(file_get_contents(resource_path('js/public.js')))->toContain("import './formulaires'")
        ->and(file_get_contents(resource_path('css/editorial.css')))->toContain('.ed-recherche button { white-space: nowrap; }');
});

it('garde le comportement du script des formulaires', function () {
    $essai = Process::path(base_path())->run(['node', '--test', 'tests/js/formulaires.test.mjs']);

    expect($essai->successful())->toBeTrue($essai->output().$essai->errorOutput());
});
