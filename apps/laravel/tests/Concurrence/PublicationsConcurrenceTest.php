<?php

use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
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
