<?php

use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Gouvernance\TraiterLitige;
use App\Actions\Pages\FaireConfirmerPage;
use App\Actions\Pages\PresenterSite;
use App\Actions\Pages\ProposerHoraires;
use App\Actions\Pages\PublierBrouillon;
use App\Actions\Pages\RetirerAncienneValeur;
use App\Actions\Pages\TraiterProposition;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\CampusSectionProposal;
use App\Models\GovernanceCase;
use App\Models\PageProposal;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\SchoolMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    // Ces scénarios font approuver la demande avant que deux agents tentent de la publier.
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_number' => 523482, 'public_slug' => 'test', 'city' => 'Brazzaville']);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $relecteur = agentInterne();
    $this->publieurs = [agentInterne('publication'), agentInterne('publication')];
    $this->accepter = function (string $section, array $champs) use ($relecteur): CampusSectionProposal {
        $item = app(ProposerRubrique::class)->enregistrer($this->mandat->user, $this->site->id, $section, $this->mandat->id, $champs);
        app(SuivreRubrique::class)->agir($relecteur, $this->site->id, $item->id, null, ['geste' => 'approuver', 'revision' => 1]);

        return $item;
    };
    $this->mot = fn (string $texte): CampusSectionProposal => ($this->accepter)('mot_direction', ['statement_body' => $texte, 'statement_stated_on' => ContenuRubrique::jour()]);
    $this->publierEnsemble = fn (CampusSectionProposal ...$items): array => $this->jouerEnSimultane(array_map(
        fn (CampusSectionProposal $item, int $i): array => ['publier-rubrique', ['acteur' => $this->publieurs[$i]->id, 'site' => $this->site->id, 'demande' => $item->id]],
        $items, array_keys($items),
    ));
    // Des contrôles qui ont lu la page et n'ont encore rien écrit ; lever le verrou 7311 les laisse finir.
    $this->controlesEnLecture = function (CampusSectionProposal $item, string $page, int $nombre): array {
        DB::select('select pg_advisory_lock(7311, 1)');
        $acteurs = array_map(fn () => $this->lancerActeur('controler-rubrique', ['demande' => $item->id, 'page' => $page], parBarriere: false), range(1, $nombre));
        $this->attendre(fn (): bool => (int) DB::scalar("select count(*) from pg_locks where locktype = 'advisory' and classid = 7311 and not granted") >= $nombre, 'contrôles en cours de lecture');

        return $acteurs;
    };
});

test('deux agents publient en même temps deux rubriques différentes : les deux passent', function () {
    $mot = ($this->mot)('Bienvenue.');
    $lieu = ($this->accepter)('localisation', ['city' => 'Brazzaville', 'landmark' => 'Face au marché']);
    expect(array_column(($this->publierEnsemble)($mot, $lieu), 'ok'))->toBe([true, true]);
    $site = $this->site->fresh();
    expect($site->page_version)->toBe(2)->and($site->statement_body)->toBe('Bienvenue.')->and($site->landmark)->toBe('Face au marché');
});

test('deux agents publient en même temps la même rubrique : le second voit le conflit', function () {
    [$premier, $second] = [($this->mot)('Premier mot.'), ($this->mot)('Second mot.')];
    $resultats = ($this->publierEnsemble)($premier, $second);
    $gagnant = $resultats[0]['ok'] ? $premier : $second;
    $refus = $resultats[$resultats[0]['ok'] ? 1 : 0];
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(1)
        ->and($refus['classe'])->toBe(ValidationException::class)
        ->and($refus['message'])->toContain('« Mot de la direction » a changé')
        ->and($this->site->fresh()->page_version)->toBe(1)
        ->and($this->site->fresh()->statement_body)->toBe($gagnant->payload['apres']['statement_body']);
});

test('NTanova corrige le même repère dans deux onglets en même temps : une seule demande reste, l’autre est remplacée', function () {
    $site = Campus::factory()->create(['city' => 'Brazzaville', 'landmark' => 'Portail gris']);
    $agents = [agentInterne('fondateur'), agentInterne('fondateur')];
    $corriger = fn (int $i, string $repere): array => ['corriger-rubrique', ['acteur' => $agents[$i]->id, 'site' => $site->id, 'rubrique' => 'localisation', 'champs' => ['city' => 'Brazzaville', 'landmark' => $repere]]];
    foreach ([[0, 0], [0, 1]] as $rang => [$premier, $second]) {
        $resultats = $this->jouerEnSimultane([$corriger($premier, 'Portail bleu '.$rang), $corriger($second, 'Portail vert '.$rang)]);
        expect(array_column($resultats, 'ok'))->toBe([true, true], json_encode($resultats));
        $ouverte = CampusSectionProposal::query()->where('campus_id', $site->id)->whereIn('status', CampusSectionProposal::EN_COURS)->sole();
        expect(array_column(array_column($resultats, 'valeur'), 'id'))->toContain($ouverte->id);
    }
    expect(CampusSectionProposal::query()->where('campus_id', $site->id)->where('status', 'remplacee')->count())->toBe(3)
        ->and(Activity::query()->where('event', 'remplacer')->count())->toBe(3);

    // Le même envoi parti deux fois n'en laisse qu'un, et ne remplace que le précédent.
    $resultats = $this->jouerEnSimultane([$corriger(0, 'Portail rouge'), $corriger(0, 'Portail rouge')]);
    expect($resultats[0]['valeur']['id'])->toBe($resultats[1]['valeur']['id'])
        ->and(CampusSectionProposal::query()->where('campus_id', $site->id)->count())->toBe(5);
});

test('un envoi croise la publication ou le retrait des horaires précédents sans doublon ni impasse', function (string $geste) {
    $horaires = function (array $choix): PageProposal {
        $item = app(ProposerHoraires::class)->handle($this->mandat->user, $this->mandat->id, $this->site->id, (string) Str::uuid(), $this->site->fresh()->page_version, $choix);
        app(TraiterProposition::class)->handle(agentInterne(), $item->id, 'approuver', 1);

        return $item;
    };
    $premier = $horaires(['soir']);
    $resultats = $this->jouerEnSimultane([
        [$geste, ['acteur' => $geste === 'publier-horaires' ? $this->publieurs[0]->id : $this->mandat->user_id, 'demande' => $premier->id, 'mandat' => $this->mandat->id, 'site' => $this->site->id]],
        ['horaires', ['auteur' => $this->mandat->user_id, 'mandat' => $this->mandat->id, 'site' => $this->site->id, 'envoi' => (string) Str::uuid(), 'horaires' => ['journee']]],
    ]);

    // Le premier geste passe toujours. L'envoi passe, ou dit que la demande précédente attend encore.
    expect($resultats[0]['ok'])->toBeTrue(json_encode($resultats));
    if (! $resultats[1]['ok']) {
        expect($resultats[1]['classe'])->toBe(ValidationException::class)->and($resultats[1]['message'])->toContain('Des horaires attendent déjà une décision.');
        $horaires(['journee']);
    }
    expect(PageProposal::query()->whereIn('status', PageProposal::EN_COURS)->count())->toBe(1)
        ->and(PageProposal::query()->count())->toBe(2)
        ->and($premier->fresh()->status)->toBe($geste === 'publier-horaires' ? 'diffusee' : 'retiree');
})->with(['publier-horaires', 'retirer-horaires']);

test('deux agents publient en même temps les mêmes horaires : une seule version paraît', function () {
    $item = app(ProposerHoraires::class)->handle($this->mandat->user, $this->mandat->id, $this->site->id, (string) Str::uuid(), 0, ['soir']);
    app(TraiterProposition::class)->handle(agentInterne(), $item->id, 'approuver', 1);
    $resultats = $this->jouerEnSimultane(array_map(fn ($agent): array => ['publier-horaires', ['acteur' => $agent->id, 'demande' => $item->id]], $this->publieurs));
    expect(array_column($resultats, 'ok'))->toBe([true, true], json_encode($resultats))
        ->and($this->site->fresh()->page_version)->toBe(1)->and($item->fresh()->status)->toBe('diffusee');
});

test('le fondateur seul appuie deux fois en même temps : une seule formation paraît', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 523483, 'public_slug' => 'atelier']);
    CampusCycle::factory()->for($site)->create(['cycle' => 'technique']);
    $fondateur = agentInterne('fondateur');
    $dossier = app(ProposerFormation::class)->ouvrir($fondateur, $site, null, 'creer', null, null, null);
    $apercu = app(ProposerFormation::class)->apercu($dossier, [
        'preuve' => app(ProposerFormation::class)->formulaire($dossier), 'titre' => 'Ébénisterie', 'cycle' => 'technique',
        'date' => ContenuFormation::jour(), 'source_origin' => 'fondateur', 'source_reference' => 'Appel avec le responsable',
    ], usage: 'publication');
    $appui = ['publier-formation-fondateur', ['acteur' => $fondateur->id, 'site' => $site->id, 'preuve' => $apercu['preuve']]];
    $resultats = $this->jouerEnSimultane([$appui, $appui]);
    expect(array_column($resultats, 'ok'))->toBe([true, true], json_encode($resultats))
        ->and($site->programs()->count())->toBe(1)->and($site->fresh()->page_version)->toBe(1);
});

test('deux contrôles lisent la page en même temps : un seul essai compte', function (bool $visible) {
    $mot = ($this->mot)('Bienvenue.');
    app(PublierRubrique::class)->handle($this->publieurs[0], $this->site->id, $mot->id, 2);
    $page = $visible ? $this->get('/ecoles/test-523482/')->assertOk()->getContent() : '';
    $controles = ($this->controlesEnLecture)($mot, $page, 2);
    DB::select('select pg_advisory_unlock(7311, 1)');
    expect(array_map(fn ($acteur): array => $this->resultat($acteur), $controles))->each->toMatchArray(['ok' => true, 'valeur' => ['en_ligne' => $visible]])
        ->and($mot->fresh()->check_attempts)->toBe(1)->and($mot->fresh()->status)->toBe($visible ? 'constatee' : 'diffusee')
        ->and(Activity::query()->where('subject_id', $mot->id)->where('event', 'constatee')->count())->toBe($visible ? 1 : 0);
})->with(['page à jour' => true, 'page en panne' => false]);

test('une publication faite pendant un contrôle l’emporte sur la page déjà lue', function () {
    $premier = ($this->mot)('Premier mot.');
    app(PublierRubrique::class)->handle($this->publieurs[0], $this->site->id, $premier->id, 2);
    $page = $this->get('/ecoles/test-523482/')->assertOk()->getContent();
    $second = ($this->mot)('Second mot.');
    [$controle] = ($this->controlesEnLecture)($premier, $page, 1);
    $publication = $this->resultat($this->lancerActeur('publier-rubrique', ['acteur' => $this->publieurs[1]->id, 'site' => $this->site->id, 'demande' => $second->id], parBarriere: false));
    DB::select('select pg_advisory_unlock(7311, 1)');
    expect($publication['ok'])->toBeTrue(json_encode($publication))
        ->and($this->resultat($controle))->toMatchArray(['ok' => true, 'valeur' => ['en_ligne' => false]])
        ->and($premier->fresh()->status)->toBe('remplacee')->and($premier->fresh()->observed_at)->toBeNull()
        ->and($second->fresh()->status)->toBe('diffusee')->and($second->fresh()->check_attempts)->toBe(0);
});

/** Une page entière chez l'école, pas encore en ligne ; `$fondateur` l'a préparée. */
function pageChezEcole(): array
{
    $site = Campus::factory()->create(['city' => 'Brazzaville', 'landmark' => 'Portail bleu']);
    CampusCycle::factory()->for($site)->create(['cycle' => 'primaire']);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $fondateur = agentInterne('fondateur');
    $page = app(PublierBrouillon::class)->preparer($fondateur, $site->id, ['source_origin' => 'relais', 'source_label' => 'Relevé fictif', 'scope_note' => 'Page entière', 'reason' => 'Essai', 'propositions' => []]);
    app(FaireConfirmerPage::class)->envoyer($fondateur, $site->id, $page->id, 1);

    return [$site, $direction, $fondateur, $page->refresh()];
}

test('deux personnes de l’école répondent en même temps à la page entière : une seule réponse compte', function () {
    [$site, $direction, , $page] = pageChezEcole();
    $responsable = SchoolMembership::factory()->gestionnaire($site)->create(['role' => RoleEcole::ResponsableDePage]);
    $reponse = fn (SchoolMembership $mandat, array $champs): array => ['repondre-page', ['acteur' => $mandat->user_id, 'mandat' => $mandat->id, 'site' => $site->id, 'page' => $page->id, 'champs' => $champs + ['revision' => $page->revision]]];
    $resultats = $this->jouerEnSimultane([$reponse($direction, ['geste' => 'confirmer']), $reponse($responsable, ['geste' => 'refuser', 'message' => 'Le repère est faux.'])]);
    $ok = array_column($resultats, 'ok');
    $page->refresh();
    expect(array_filter($ok))->toHaveCount(1, json_encode($resultats))
        ->and($resultats[$ok[0] ? 1 : 0]['classe'])->toBe(ValidationException::class)
        ->and($page->status)->toBe($ok[0] ? 'confirmee' : 'refusee')
        ->and($page->confirmed_by)->toBe($ok[0] ? $direction->user_id : null)
        ->and($page->revision)->toBe(3)
        ->and($site->fresh()->publication)->toBe(Publication::Brouillon);
});

test('l’école retire son accord pendant que NTanova publie : la page paraît avec son accord, ou ne paraît pas', function () {
    [$site, $direction, $fondateur, $page] = pageChezEcole();
    app(FaireConfirmerPage::class)->repondre($direction->user, $site->id, $page->id, $direction->id, ['geste' => 'confirmer', 'revision' => $page->revision]);
    $resultats = $this->jouerEnSimultane([
        ['publier-page', ['acteur' => $fondateur->id, 'page' => $page->id, 'revision' => 3]],
        ['repondre-page', ['acteur' => $direction->user_id, 'mandat' => $direction->id, 'site' => $site->id, 'page' => $page->id, 'champs' => ['geste' => 'annuler', 'revision' => 3]]],
    ]);
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(1, json_encode($resultats));
    $publiee = $resultats[0]['ok'];
    expect($site->fresh()->publication)->toBe($publiee ? Publication::Publiee : Publication::Brouillon)
        ->and($page->fresh()->status)->toBe($publiee ? 'publiee' : 'refusee');
});

test('un ancien numéro retiré deux fois en même temps ne laisse qu’une décision', function (bool $memePersonne) {
    $site = Campus::factory()->publiee()->create(['public_number' => 523483, 'public_slug' => 'ancien', 'public_phone' => '242060000041', 'public_phone_agreed_on' => '2026-10-02', 'signboard_phone' => '242060000041']);
    $preuve = app(RetirerAncienneValeur::class)->lire($site, RubriquePublique::Telephone)['preuve'];
    $resultats = $this->jouerEnSimultane(array_map(fn (int $i): array => ['retirer-ancienne', ['acteur' => $this->publieurs[$memePersonne ? 0 : $i]->id, 'site' => $site->id, 'rubrique' => 'telephone', 'preuve' => $preuve]], [0, 1]));
    // La même personne lit deux fois « retiré » ; l'autre apprend que c'est déjà fait.
    expect(count(array_filter(array_column($resultats, 'ok'))))->toBe($memePersonne ? 2 : 1)
        ->and(DB::table('publication_decisions')->where('campus_id', $site->id)->count())->toBe(1)
        ->and($site->refresh()->only(['public_phone', 'signboard_phone', 'page_version']))->toBe(['public_phone' => null, 'signboard_phone' => null, 'page_version' => 1]);
})->with(['la même personne' => [true], 'deux personnes' => [false]]);

test('un nouveau numéro publié croise la décision sur le retrait : il paraît, et l’ancien ne revient pas', function (string $decision) {
    $site = Campus::factory()->publiee()->create(['public_number' => 523484, 'public_slug' => 'nouveau-numero', 'public_phone' => '242060000041', 'public_phone_agreed_on' => '2026-10-02', 'signboard_phone' => '242060000042']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $retrait = app(ProposerRubrique::class)->retirerEnUrgence($mandat->user, $site->id, 'telephone', '242060000041', 'Raison fictive', $mandat->id);
    $accord = PublicationAgreement::factory()->for($site)->create(['membership_id' => $mandat->id, 'membership_revision' => $mandat->fresh()->revision, 'author_id' => $mandat->user_id,
        'section' => RubriquePublique::Telephone, 'status' => 'verifie', 'verified_by' => $this->publieurs[1]->id, 'verified_at' => now(), 'payload' => ['numero' => '242060000043']])->fresh();
    $accord->forceFill(['fingerprint' => $accord->empreinte()])->save();

    [$publication, $reponse] = $this->jouerEnSimultane([
        ['publier-accord', ['acteur' => $this->publieurs[0]->id, 'accord' => $accord->id, 'revision' => $accord->revision]],
        ['decider-rubrique', ['acteur' => $this->publieurs[1]->id, 'site' => $site->id, 'demande' => $retrait->id, 'decision' => $decision]],
    ]);

    // Soit la décision passe avant la publication, soit elle apprend que la demande est déjà fermée : jamais les deux.
    expect($publication['ok'])->toBeTrue(json_encode($publication))
        ->and($retrait->refresh()->status)->toBe($reponse['ok'] && $decision === 'refuser' ? 'refusee' : 'remplacee')
        ->and(app(PresenterSite::class)->handle($site->fresh(), [])['telephone'])->toBe('+242060000043')
        ->and($site->fresh()->public_phone)->toBeNull();
})->with(['refuser', 'approuver']);

test('un ancien prix retiré par l’école dans deux onglets ne laisse qu’une décision', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 523484, 'public_slug' => 'ancien-prix']);
    $prix = CampusFee::factory()->for($site)->create(['cycle' => CampusCycle::factory()->for($site)->create(['cycle' => 'primaire'])->cycle]);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $preuve = app(RetirerAncienneValeur::class)->lire($site, RubriquePublique::Frais)['preuve'];
    $geste = ['retirer-ancien-prix-ecole', ['acteur' => $direction->user_id, 'mandat' => $direction->id, 'site' => $site->id, 'preuve' => $preuve]];
    $resultats = $this->jouerEnSimultane([$geste, $geste]);
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(2)
        ->and(DB::table('publication_decisions')->where('campus_id', $site->id)->count())->toBe(1)
        ->and($site->refresh()->page_version)->toBe(1)->and($prix->refresh()->retired_at)->not->toBeNull();
});

test('deux envois du même retrait au même instant ne font qu’une demande', function (bool $memePersonne) {
    $site = Campus::factory()->publiee()->create(['public_number' => 523485, 'public_slug' => 'retrait-double', 'public_phone' => '242060000041', 'public_phone_agreed_on' => '2026-10-02']);
    $agents = [agentInterne('fondateur'), agentInterne()];
    $resultats = $this->jouerEnSimultane(array_map(fn (int $i): array => ['retirer-en-urgence', [
        'acteur' => $agents[$memePersonne ? 0 : $i]->id, 'site' => $site->id, 'rubrique' => 'telephone', 'cible' => '242060000041', 'motif' => "Envoi {$i}",
    ]], [0, 1]));
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(2, json_encode($resultats))
        ->and(CampusSectionProposal::query()->where('campus_id', $site->id)->count())->toBe(1)
        ->and(app(PresenterSite::class)->handle($site->fresh(), [])['telephone'])->toBeNull();
})->with(['la même personne' => [true], 'deux personnes' => [false]]);

test('un retrait terminé deux fois depuis le même message ne laisse qu’une décision', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 523486, 'public_slug' => 'retrait-message', 'public_phone' => '242060000041', 'public_phone_agreed_on' => '2026-10-02']);
    $message = PublicRequest::factory()->create(['kind' => 'retrait', 'campus_id' => $site->id, 'state' => 'ouverte', 'opened_at' => now(), 'reply_channel' => 'email', 'reply_state' => 'a_faire',
        'versions' => [1 => ['content' => ['aRetirer' => 'tel'], 'received_at' => now()->toIso8601String(), 'late' => false]],
        'handling' => ['removal' => ['outcome' => 'concernee', 'check_kind' => 'numero', 'checked_at' => now()->toIso8601String()]]])->refresh();
    $fondateur = agentInterne('fondateur');
    $geste = ['message', ['acteur' => $fondateur->id, 'message' => $message->id, 'version' => $message->row_version, 'geste' => 'retirer', 'champs' => ['quoi' => 'telephone', 'cible' => '242060000041']]];
    $resultats = $this->jouerEnSimultane([$geste, $geste]);
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(1, json_encode($resultats))
        ->and($message->refresh()->decision)->toBe('retiree')
        ->and(CampusSectionProposal::query()->where('campus_id', $site->id)->count())->toBe(1)
        ->and(DB::table('publication_decisions')->where('campus_id', $site->id)->count())->toBe(1);
});

test('un désaccord ouvert pendant une publication attend qu’elle finisse, même quand il nomme un autre site', function (bool $autreSite) {
    $lieu = ($this->accepter)('localisation', ['city' => 'Brazzaville', 'landmark' => 'Face au marché']);
    $annexe = Campus::factory()->publiee()->create(['institution_id' => $this->site->institution_id, 'public_number' => 523483, 'public_slug' => 'annexe', 'label' => 'Annexe']);
    $fondateur = agentInterne('fondateur');
    DB::beginTransaction();
    app(PublierRubrique::class)->handle($this->publieurs[0], $this->site->id, $lieu->id, 2);
    $ouverture = $this->lancerActeur('ouvrir-desaccord', ['acteur' => $fondateur->id, 'ecole' => $this->site->institution_id, 'site' => $autreSite ? $annexe->id : null], parBarriere: false);
    $this->attendre(fn (): bool => $this->attentesDeVerrouDeLigne() >= 1, 'désaccord qui attend la publication');
    expect(GovernanceCase::query()->count())->toBe(0);
    DB::commit();
    expect($this->resultat($ouverture)['ok'])->toBeTrue()
        ->and($lieu->refresh()->status)->toBe('diffusee')
        ->and(GovernanceCase::query()->whereNull('closed_at')->count())->toBe(1);
})->with(['toute l’école' => false, 'un autre site' => true]);

test('une publication lancée pendant l’ouverture d’un désaccord l’attend, puis ne laisse rien paraître', function (bool $autreSite) {
    $lieu = ($this->accepter)('localisation', ['city' => 'Brazzaville', 'landmark' => 'Face au marché']);
    $annexe = Campus::factory()->publiee()->create(['institution_id' => $this->site->institution_id, 'public_number' => 523483, 'public_slug' => 'annexe', 'label' => 'Annexe']);
    $fondateur = agentInterne('fondateur');
    DB::beginTransaction();
    app(TraiterLitige::class)->ouvrir($fondateur, $this->site->institution_id, $autreSite ? $annexe->id : null, 'Deux personnes disent diriger l’école.');
    $publication = $this->lancerActeur('publier-rubrique', ['acteur' => $this->publieurs[0]->id, 'site' => $this->site->id, 'demande' => $lieu->id], parBarriere: false);
    $this->attendre(fn (): bool => $this->attentesDeVerrouDeLigne() >= 1, 'publication qui attend le désaccord');
    DB::commit();
    $resultat = $this->resultat($publication);
    expect($resultat['ok'])->toBeFalse()->and($resultat['message'])->toContain('Un désaccord est ouvert sur cette école')
        ->and($lieu->refresh()->status)->toBe('acceptee')->and($this->site->refresh()->landmark)->not->toBe('Face au marché');
})->with(['toute l’école' => false, 'un autre site' => true]);
