<?php

use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->site = Campus::factory()->publiee()->create(['public_number' => 524310, 'public_slug' => 'les-palmiers']);
    $this->site->cycles()->create(['cycle' => 'autre_formation']);
    $this->programme = CampusProgram::factory()->for($this->site)->create(['cycle' => 'autre_formation', 'title' => 'Anglais', 'public_code' => 'anglais',
        'sessions' => [['code' => 'debutants', 'title' => 'Débutants', 'slots' => [['day' => 1, 'start' => '18:30', 'end' => '20:00']]]]]);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->parent = User::factory()->create(['name' => 'Prénom Secret', 'email' => 'secret@exemple.test']);
    $this->poser = fn (array $etat = []): SchoolEnquiry => SchoolEnquiry::factory()->pourSite($this->site)->create(['user_id' => $this->parent->id, ...$etat]);
    $this->page = fn (string $url): HTMLDocument => HTMLDocument::createFromString($this->actingAs($this->direction->user)->get($url)->assertOk()->getContent(), LIBXML_NOERROR);
    $this->mots = fn ($noeud): string => trim(preg_replace('/\s+/u', ' ', $noeud->textContent));
});

test('les questions qui attendent viennent d’abord, relance comprise, avec le groupe demandé', function () {
    // Une personne par question : chacune est une conversation.
    $this->poser = fn (array $etat = []): SchoolEnquiry => SchoolEnquiry::factory()->pourSite($this->site)->create(['user_id' => User::factory()->create()->id, ...$etat]);
    $this->travel(-3)->days();
    $repondue = ($this->poser)(['context_label' => 'Français', 'context_kind' => 'formation', 'answer' => 'Oui.', 'answered_at' => now(), 'answer_membership_id' => $this->direction->id]);
    $relancee = ($this->poser)(['context_label' => 'Couture', 'context_kind' => 'formation', 'answer' => 'Oui.', 'answered_at' => now(), 'answer_membership_id' => $this->direction->id]);
    $relancee->messages()->forceCreate(['sender_side' => 'visiteur', 'sender_user_id' => $relancee->user_id, 'body' => 'Et le samedi ?', 'created_at' => now()->addMinute()]);
    $nouvelle = ($this->poser)(['context_label' => 'Anglais · Débutants', 'context_kind' => 'groupe']);
    $close = ($this->poser)(['context_label' => 'Dessin', 'context_kind' => 'formation', 'closed_at' => now()]);
    $this->travelBack();
    $repondue->touch();

    $doc = ($this->page)(route('ecole.page.questions.index', 524310));
    $fils = array_map(fn ($a) => basename($a->getAttribute('href')), iterator_to_array($doc->querySelectorAll('main a.choix-conv')));
    expect(array_slice($fils, 0, 2))->toEqualCanonicalizing([$nouvelle->id, $relancee->id])->and(array_slice($fils, 2))->toBe([$repondue->id, $close->id])
        ->and(array_map(fn ($a) => ($this->mots)($a), iterator_to_array($doc->querySelectorAll('.conv-onglets a'))))->toBe(['Toutes', 'À répondre 2', 'Terminées']);
    $ids = fn (string $vue) => array_map(fn ($a) => basename(parse_url($a->getAttribute('href'), PHP_URL_PATH)),
        iterator_to_array(($this->page)(route('ecole.page.questions.index', [524310, 'voir' => $vue]))->querySelectorAll('a.choix-conv')));
    expect($ids('a-repondre'))->toEqualCanonicalizing([$nouvelle->id, $relancee->id])->and($ids('terminees'))->toBe([$close->id]);
    $main = ($this->mots)($doc->querySelector('main'));
    expect($main)->toContain('Anglais · Débutants')->not->toContain('Secret')->not->toContain('secret@exemple.test');
});

test('une question se lit comme une conversation, et la réponse s’écrit juste dessous', function () {
    $question = ($this->poser)(['topic' => 'inscription', 'context_label' => 'Anglais · Débutants', 'context_kind' => 'groupe', 'program_id' => $this->programme->id,
        'program_public_code' => 'anglais', 'group_code' => 'debutants', 'context_snapshot' => ['horaire' => 'Lundi 18 h 30 – 20 h']]);
    $url = route('ecole.page.questions.lire', [524310, $question]);
    $doc = ($this->page)($url);
    $messages = $doc->querySelectorAll('ol.fil-messages > li.message-fil');
    expect($messages->length)->toBe(1)->and($doc->querySelector('.conv-pied form textarea[name="reponse"]'))->not->toBeNull()
        ->and(($this->mots)($doc->querySelector('main h1')))->toBe('Questions reçues')
        ->and(($this->mots)($doc->querySelector('main')))->toContain('Lundi 18 h 30 – 20 h')->not->toContain('Secret')->not->toContain('secret@exemple.test');

    $this->post(route('ecole.page.questions.repondre', [524310, $question]), ['reponse' => 'Oui, dès le 12 janvier.'])->assertRedirect($url);
    $doc = ($this->page)($url);
    expect($doc->querySelectorAll('ol.fil-messages > li.message-fil')->length)->toBe(2)->and($doc->querySelector('textarea[name="reponse"]'))->toBeNull()
        ->and(($this->mots)($doc->querySelector('ol.fil-messages > .message-fil-moi')))->toContain('Oui, dès le 12 janvier.');

    // Côté visiteur, la même conversation est retournée : sa question est la sienne, et le groupe est le bon.
    $lu = HTMLDocument::createFromString($this->actingAs($this->parent)->get(route('dialogue.lire', $question))->assertOk()->getContent(), LIBXML_NOERROR);
    expect(($this->mots)($lu->querySelector('main')))->toContain('Groupe demandé : Anglais · Débutants')->toContain('Oui, dès le 12 janvier.')
        ->and($lu->querySelectorAll('.message-fil-moi')->length)->toBe(1)->and(($this->mots)($lu->querySelector('.message-fil-moi')))->toStartWith('Vous');
});

test('depuis la question, la direction ouvre le groupe à corriger ; qui ne tient pas la page ne voit pas ce lien', function () {
    $question = ($this->poser)(['topic' => 'horaires', 'context_label' => 'Anglais · Débutants', 'context_kind' => 'groupe', 'program_id' => $this->programme->id,
        'program_public_code' => 'anglais', 'group_code' => 'debutants']);
    $url = route('ecole.page.questions.lire', [524310, $question]);
    $lien = ($this->page)($url)->querySelector('.corriger-page a')->getAttribute('href');
    expect($lien)->toBe(route('ecole.page.formations.preparer', [524310, 'operation' => 'modifier_groupe', 'formation' => $this->programme->id, 'groupe' => 'debutants', 'question_ouverte' => $question->id]));
    $this->get($lien)->assertOk();

    // Le groupe a disparu de la page : le lien mène au sujet, jamais à une page introuvable.
    $this->programme->update(['sessions' => []]);
    foreach (($this->page)($url)->querySelectorAll('.corriger-page a') as $a) {
        $this->get($a->getAttribute('href'))->assertOk();
    }
});

test('le lien vers la page suit ce que demande vraiment la famille, et l’écran de correction ramène à la question', function (string $sujet, string $texte, string $adresse) {
    $question = ($this->poser)(['topic' => $sujet, 'question' => $texte]);
    $url = route('ecole.page.questions.lire', [524310, $question]);
    $lien = ($this->page)($url)->querySelector('.corriger-page a')->getAttribute('href');
    expect($lien)->toBe(url($adresse).'?question_ouverte='.$question->id);
    $retour = fn (string $ou) => array_filter(iterator_to_array(($this->page)($ou)->querySelectorAll('main a')), fn ($a) => ($this->mots)($a) === 'Revenir à la question');

    $hub = route('ecole.page.hub', 524310);
    expect($retour($hub))->toBe([])->and(current($retour($lien))->getAttribute('href'))->toBe($url)
        // Le lien tient d'un écran de correction à l'autre, puis s'efface quand la question est rouverte.
        ->and(current($retour($hub))->getAttribute('href'))->toBe($url);
    ($this->page)($url);
    expect($retour($hub))->toBe([]);
})->with([
    'un livre' => ['inscription', 'Faut-il acheter un livre pour le cours d’espagnol ?', '/mon-ecole/524310/page-publique'],
    'une inscription' => ['inscription', 'Quand commencent les INSCRIPTIONS ?', '/mon-ecole/524310/page-publique/admissions'],
    'autre chose' => ['autre', 'Y a-t-il une cantine ?', '/mon-ecole/524310/page-publique'],
]);

test('le bouton vers la page dit « Ajouter » tant que la rubrique est vide, « Corriger » ensuite', function (string $sujet, string $rubrique, Closure $remplir) {
    $this->programme->delete();
    $question = ($this->poser)(['topic' => $sujet, 'question' => 'Quand commencent les inscriptions ?']);
    $bouton = fn (): string => ($this->mots)(($this->page)(route('ecole.page.questions.lire', [524310, $question]))->querySelector('.corriger-page a'));
    expect($bouton())->toBe('Ajouter « '.$rubrique.' »');
    $remplir($this->site);
    expect($bouton())->toBe('Corriger « '.$rubrique.' »');
})->with([
    'frais' => ['frais', 'Frais de scolarité', fn (Campus $site) => CampusFee::factory()->create(['campus_id' => $site->id, 'cycle' => 'autre_formation'])],
    'horaires' => ['horaires', 'Cycles, langues et horaires', fn (Campus $site) => $site->forceFill(['shifts' => ['matin']])->save()],
    'formations' => ['formation', 'Formations et groupes de cours', fn (Campus $site) => CampusProgram::query()->whereKey(CampusProgram::factory()->for($site)->create(['cycle' => 'autre_formation', 'title' => 'Couture', 'public_code' => 'couture'])->id)->exists()],
]);

test('une personne fait une seule conversation ; l’école choisit à quelle question elle répond', function () {
    $this->travel(-2)->days();
    $inscription = ($this->poser)(['topic' => 'inscription', 'question' => 'Comment inscrire ?']);
    $this->travelBack();
    $horaires = ($this->poser)(['topic' => 'horaires', 'question' => 'Cours le samedi ?']);
    $voisin = SchoolEnquiry::factory()->pourSite($this->site)->create(['user_id' => User::factory()->create()->id]);

    $doc = ($this->page)(route('ecole.page.questions.index', 524310));
    expect($doc->querySelectorAll('.conv-liste li')->length)->toBe(2)
        ->and($doc->querySelector('.menu-local .menu-nouveaux')->getAttribute('data-n'))->toBe('2');

    $doc = ($this->page)(route('ecole.page.questions.lire', [524310, $horaires]));
    $choix = array_map(fn ($o) => $o->getAttribute('value'), iterator_to_array($doc->querySelectorAll('select[name="question"] option')));
    // La plus ancienne d'abord.
    expect($doc->querySelectorAll('ol.fil-messages > li.message-fil')->length)->toBe(2)->and($choix)->toBe([$inscription->id, $horaires->id]);

    $repondre = route('ecole.page.questions.repondre', [524310, $horaires]);
    // La question d'une autre personne ne se vise pas depuis cette conversation.
    $this->post($repondre, ['question' => $voisin->id, 'reponse' => 'Non.'])->assertNotFound();
    expect($voisin->fresh()->answered_at)->toBeNull();

    $this->post($repondre, ['question' => $inscription->id, 'reponse' => 'Passez lundi.'])
        ->assertRedirect(route('ecole.page.questions.lire', [524310, $horaires]));
    expect($inscription->fresh()->answered_at)->not->toBeNull()->and($horaires->fresh()->answered_at)->toBeNull();
    $doc = ($this->page)(route('ecole.page.questions.lire', [524310, $horaires]));
    expect($doc->querySelector('input[name="question"]')->getAttribute('value'))->toBe($horaires->id);
});

test('terminer ou signaler vaut pour toute la conversation, et elle se voit terminée', function (string $geste) {
    $premiere = ($this->poser)(['topic' => 'inscription']);
    $seconde = ($this->poser)(['topic' => 'horaires']);
    $voisin = SchoolEnquiry::factory()->pourSite($this->site)->create(['user_id' => User::factory()->create()->id]);
    $url = route('ecole.page.questions.lire', [524310, $seconde]);
    ($this->page)($url);

    $this->post(route('ecole.page.questions.'.$geste, [524310, $seconde]), ['motif' => 'Propos injurieux'])->assertRedirect($url);
    expect($premiere->fresh()->estClos())->toBeTrue()->and($seconde->fresh()->estClos())->toBeTrue()->and($voisin->fresh()->estClos())->toBeFalse();

    $doc = ($this->page)($url);
    expect($doc->querySelector('.conv-fil')->classList->contains('conv-fil-clos'))->toBeTrue()
        ->and($doc->querySelector('textarea[name="reponse"]'))->toBeNull()
        ->and(($this->mots)($doc->querySelector('.conv-pied')))->toContain('Conversation terminée');
})->with(['clore', 'signaler']);

test('selon le motif, l’école pose dans sa réponse ce que sa page dit déjà, sans rien inventer', function () {
    $lire = fn (array $etat) => ($this->page)(route('ecole.page.questions.lire', [524310, SchoolEnquiry::factory()->pourSite($this->site)->create(['user_id' => User::factory()->create()->id, ...$etat])]));
    $textes = fn (HTMLDocument $doc): array => array_map(fn ($b) => $b->getAttribute('data-inserer'), iterator_to_array($doc->querySelectorAll('.conv-pretes button')));

    expect($textes($lire(['topic' => 'horaires'])))->toBe(['Anglais · Débutants : Lundi 18 h 30 – 20 h.'])
        ->and($textes($lire(['topic' => 'autre'])))->toBe([]);
    $sansPrix = $lire(['topic' => 'frais']);
    expect($textes($sansPrix))->toBe([])->and($sansPrix->querySelector('.corriger-page a'))->not->toBeNull();

    CampusFee::factory()->create(['campus_id' => $this->site->id, 'cycle' => 'autre_formation', 'program_id' => $this->programme->id, 'minimum' => 15000, 'maximum' => 15000, 'period' => 'mois']);
    $prix = $textes($lire(['topic' => 'frais']));
    expect($prix)->toHaveCount(1)->and($prix[0])->toStartWith('Anglais : ')->toContain("15\u{A0}000\u{A0}FCFA par mois");
});
