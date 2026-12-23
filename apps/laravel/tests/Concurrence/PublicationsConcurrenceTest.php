<?php

use App\Actions\Pages\ProposerHoraires;
use App\Actions\Pages\TraiterProposition;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
