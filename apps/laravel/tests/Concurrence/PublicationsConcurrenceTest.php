<?php

use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Pages\ProposerHoraires;
use App\Actions\Pages\TraiterProposition;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->create(['public_number' => 523482, 'public_slug' => 'test', 'city' => 'Brazzaville']);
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
