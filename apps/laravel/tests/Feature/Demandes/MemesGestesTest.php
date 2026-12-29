<?php

use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Rubriques\ElementRubrique;
use App\Enums\ModePublication;
use App\Models\CampusProgram;
use App\Models\SchoolMembership;
use Database\Seeders\RoleSeeder;
use Dom\HTMLDocument;

require_once __DIR__.'/../Admin/demandes.php';

beforeEach(fn () => $this->seed(RoleSeeder::class));

/** Les quatre demandes, l'écran de chacune, et son nom chez nous pour « à relire » puis « à publier ». */
dataset('quatre demandes', [
    'une rubrique' => ['rubriques', 'envoyee', 'acceptee', 'admin.rubriques.index'],
    'une formation' => ['formations', 'envoyee', 'acceptee', 'admin.formations.site'],
    'des horaires' => ['horaires', 'envoyee', 'acceptee', 'admin.relecture'],
    'une autorisation' => ['accords', 'soumis', 'verifie', 'admin.accords'],
]);

/** L'écran de cette demande, puis « À traiter » : les deux endroits où elle se décide. */
function deuxEcrans(string $ecran, string $cle, object $item): array
{
    $agent = agentInterne('fondateur');
    $lire = fn (string $url): HTMLDocument => HTMLDocument::createFromString(ouvrirEnInterne($agent, $url)->assertOk()->getContent(), LIBXML_NOERROR);

    return [$lire(route($ecran, $ecran === 'admin.formations.site' ? $item->campus_id : [])), accueil($agent, ['demande' => $cle])];
}

/** @return list<string> */
function boutonsDe(HTMLDocument $page, string $id): array
{
    $demande = $page->getElementById('demande-'.$id);
    expect($demande)->not->toBeNull();

    return array_values(array_map(fn ($bouton): string => trim((string) $bouton->textContent), iterator_to_array($demande->querySelectorAll('button'))));
}

test('les quatre demandes disent les mêmes mots pour les mêmes gestes', function (string $source, string $envoyee, string $acceptee, string $ecran) {
    [$cle, $item] = demandeDe($source, $envoyee);
    foreach (deuxEcrans($ecran, $cle, $item) as $page) {
        expect($page->querySelector('main')->textContent)->toContain('Accepter', 'Refuser')
            ->not->toContain('Approuver')->not->toContain('Accepter la proposition')->not->toContain('cette version')->not->toContain('Valider la vérification')->not->toContain('avec ce motif');
    }
    [$cle, $item] = demandeDe($source, $acceptee);
    foreach (deuxEcrans($ecran, $cle, $item) as $page) {
        $publier = array_filter(iterator_to_array($page->querySelectorAll('main button')), fn ($bouton): bool => str_starts_with(trim((string) $bouton->textContent), 'Publier'));
        expect(array_values(array_unique(array_map(fn ($bouton): string => trim((string) $bouton->textContent), $publier))))->toBe(['Publier']);
    }
})->with('quatre demandes');

test('qui n’a pas le droit de publier ne voit pas « Publier »', function (string $source, string $envoyee, string $acceptee) {
    [$cle] = demandeDe($source, $acceptee);
    $page = accueil(agentInterne('decideur'), ['demande' => $cle]);
    expect(array_filter(iterator_to_array($page->querySelectorAll('main button')), fn ($bouton): bool => trim((string) $bouton->textContent) === 'Publier'))->toBe([]);
})->with('quatre demandes');

test('les quatre demandes ont la même présentation et les mêmes boutons', function (string $source, string $envoyee, string $acceptee, string $ecran) {
    // Une autorisation se refuse ou s'accepte : elle n'a pas d'aller-retour avec l'école.
    $precision = $source === 'accords' ? [] : ['Demander une précision'];
    [$cle, $item] = demandeDe($source, $envoyee);
    foreach (deuxEcrans($ecran, $cle, $item) as $page) {
        expect(boutonsDe($page, $item->id))->toBe(['Accepter', ...$precision, 'Refuser'])
            ->and($page->querySelector('#demande-'.$item->id.' .comparaison, #demande-'.$item->id.' .indication'))->not->toBeNull()
            ->and((string) $page->querySelector('main')->textContent)->not->toContain('Tout accepter');
    }
    [$cle, $item] = demandeDe($source, $acceptee);
    foreach (deuxEcrans($ecran, $cle, $item) as $page) {
        expect(boutonsDe($page, $item->id))->toBe(['Publier', ...($source === 'accords' ? ['Retirer cet accord'] : $precision)])
            ->and($page->getElementById('publier-'.$item->id))->not->toBeNull();
    }
})->with('quatre demandes');

test('sur l’écran des horaires et des autorisations, un refus sans raison garde ce qui est écrit', function (string $source, string $etat, string $ecran, string $champ, int $max) {
    [, $item] = demandeDe($source, $etat);
    $agent = agentInterne('fondateur');
    $page = HTMLDocument::createFromString(ouvrirEnInterne($agent, route($ecran))->assertOk()->getContent(), LIBXML_NOERROR);
    appuyer($agent, $page, 'Refuser', [$champ => '  '])->assertRedirect();
    $this->get(route($ecran))->assertOk()->assertSeeText('« Motif du refus » est vide.');

    $long = str_repeat('é', $max + 1);
    $page = HTMLDocument::createFromString($this->from(route($ecran))->get(route($ecran))->getContent(), LIBXML_NOERROR);
    appuyer($agent, $page, 'Refuser', [$champ => $long])->assertRedirect();
    $page = HTMLDocument::createFromString($this->get(route($ecran))->assertOk()->getContent(), LIBXML_NOERROR);
    expect((string) $page->querySelector('#demande-'.$item->id.' textarea[aria-invalid]')?->textContent)->toBe($long)
        ->and($item->fresh()->status)->toBe($etat);
})->with([
    'horaires' => ['horaires', 'envoyee', 'admin.relecture', 'message', 500],
    'autorisation' => ['accords', 'soumis', 'admin.accords', 'motif', 300],
]);

test('une demande dépassée ne propose que de refuser, à l’écran comme sur le serveur', function (string $source, string $ecran) {
    [$cle, $item] = demandeDe($source, 'envoyee');
    if ($source === 'formations') {
        $item->campus->forceFill(['publication_mode' => ModePublication::Relecture])->save();
        $formation = CampusProgram::factory()->create(['campus_id' => $item->campus_id]);
        [$mandat, $proposer] = [SchoolMembership::findOrFail($item->membership_id), app(ProposerFormation::class)];
        $dossier = $proposer->ouvrir($mandat->user, $item->campus->load('institution'), $mandat, 'corriger', $formation->id, null, null);
        $apercu = $proposer->apercu($dossier, ['preuve' => $proposer->formulaire($dossier), 'date' => ContenuFormation::jour(), 'titre' => 'Couture du soir', 'cycle' => 'autre_formation']);
        $item = $proposer->envoyer($mandat->user, $dossier, $apercu['preuve']);
        $cle = 'formations.'.$item->id;
        $formation->update(['title' => 'Un nom publié entre-temps']);
    } else {
        $item->forceFill($source === 'horaires' ? ['shifts_before' => ['soir']]
            : ['payload' => [ElementRubrique::AVANT => ['statement_body' => 'Un mot que la page ne montre plus.', 'statement_stated_on' => '2026-11-01']] + $item->payload])->save();
    }
    foreach (deuxEcrans($ecran, $cle, $item) as $page) {
        expect(boutonsDe($page, $item->id))->toBe(['Refuser'])
            ->and($page->getElementById('demande-'.$item->id)->textContent)->toContain('Refuse cette demande.')->not->toContain('demande une précision');
    }
    $agent = agentInterne('fondateur');
    $adresse = match ($source) {
        'rubriques' => route('admin.rubriques.agir', [$item->campus_id, $item]),
        'formations' => route('admin.formations.agir', [$item->campus_id, $item]),
        'horaires' => route('admin.relecture.agir', $item),
    };
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post($adresse, ['geste' => 'preciser', 'revision' => $item->revision, 'message' => 'Laquelle garder ?'])
        ->assertSessionHasErrors('conflit');
    expect($item->fresh()->status)->toBe('envoyee');
    $this->post($adresse, ['geste' => 'refuser', 'revision' => $item->revision, 'message' => 'La page a changé.'])->assertSessionHasNoErrors();
    expect($item->fresh()->status)->toBe('refusee');
})->with([
    'une rubrique' => ['rubriques', 'admin.rubriques.index'],
    'une formation' => ['formations', 'admin.formations.site'],
    'des horaires' => ['horaires', 'admin.relecture'],
]);
