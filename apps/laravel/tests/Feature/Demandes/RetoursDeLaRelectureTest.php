<?php

use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * Ce qu'une directrice lit après son envoi : le refus et sa raison en premier, des phrases qui disent ce qui manque,
 * et le nom de chaque champ comme il est écrit à l'écran.
 */

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'centre', 'public_number' => 610120, 'city' => 'Pointe-Noire']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->agent = agentInterne();
    $this->ecole = fn () => $this->flushSession()->actingAs($this->direction->user);
    $this->interne = fn () => $this->flushSession()->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
    $this->envoyer = fn (string $rubrique, array $champs): CampusSectionProposal => app(ProposerRubrique::class)
        ->enregistrer($this->direction->user, $this->site->id, $rubrique, $this->direction->id, $champs);
    $this->equipement = fn (string $cle): CampusSectionProposal => ($this->envoyer)('equipements', ['observed_on' => ContenuRubrique::jour(), 'equipements' => [$cle => ['value' => 'present']]]);
    $this->agir = fn (CampusSectionProposal $item, string $geste, string $message = '', bool $ecole = false) => app(SuivreRubrique::class)
        ->agir($ecole ? $this->direction->user : $this->agent, $this->site->id, $item->id, $ecole ? $this->direction->id : null,
            ['geste' => $geste, 'revision' => $item->fresh()->revision, 'message' => $message, 'confirmation' => '1']);
    // Le texte du seul bloc « Vos demandes ».
    $this->demandes = function (): string {
        $html = ($this->ecole)()->get(route('ecole.page.hub', $this->site->public_number))->assertOk()->getContent();
        $bloc = HTMLDocument::createFromString(str_replace('<', ' <', $html), LIBXML_NOERROR)->querySelector('section.demandes-page');

        return trim(preg_replace('/\s+/u', ' ', $bloc->textContent ?? ''));
    };
});

test('une demande refusée ouvre « Vos demandes » avec sa raison, jusqu’au nouvel envoi', function () {
    $refusee = ($this->equipement)('cloture');
    ($this->envoyer)('mot_direction', ['statement_body' => 'Bienvenue.', 'statement_stated_on' => ContenuRubrique::jour()]);
    ($this->agir)($refusee, 'refuser', 'La photo montre un terrain ouvert.');

    expect(($this->demandes)())->toStartWith('Vos demandes (2)')
        ->toMatch('/Équipements sur place · Clôture.*Refusée.*La photo montre un terrain ouvert\..*Mot de la direction/u');

    $this->travel(1)->minutes();
    ($this->equipement)('cloture');
    expect(($this->demandes)())->toStartWith('Vos demandes (2)')->not->toContain('Refusée')->not->toContain('terrain ouvert');
});

test('montrer les refus ne coûte aucune requête', function () {
    $formation = CampusProgram::factory()->for($this->site)->create(['title' => 'Couture', 'cycle' => 'primaire']);
    $refusee = ($this->equipement)('cloture');
    $action = app(ProposerFormation::class);
    $dossier = $action->ouvrir($this->direction->user, $this->site->fresh('institution'), $this->direction, 'retirer', $formation->id, null, null);
    $apercu = $action->apercu($dossier, ['preuve' => $action->formulaire($dossier), 'date' => ContenuRubrique::jour(), 'motif' => 'Terminée']);
    $offre = $action->envoyer($this->direction->user, $dossier, $apercu['preuve']);
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->demandes)();

        return count(DB::getQueryLog());
    };
    // Refusées toutes les deux : d'abord avant leur envoi, donc remplacées, puis après, donc à lire.
    $refuser = fn (Carbon $quand) => array_map(fn (Model $item) => $item->forceFill([
        'status' => 'refusee', 'decided_at' => $quand, 'decided_by' => $this->agent->id, 'dialogue' => [['geste' => 'refuser', 'texte' => 'À revoir.']],
    ])->save(), [$offre, $refusee]);
    $refuser(now()->subHour());
    $compter();
    $sansRefus = $compter();
    $refuser(now()->addHour());
    expect($compter())->toBe($sansRefus)->and(($this->demandes)())->toStartWith('Vos demandes (2)')->toContain('Couture');
});

test('un refus seul suffit à montrer « Vos demandes », et l’administration ne le compte pas comme ouvert', function () {
    $refusee = ($this->equipement)('eau');
    ($this->agir)($refusee, 'refuser', 'Le robinet est à sec.');

    expect(($this->demandes)())->toStartWith('Vos demandes (1)')->toContain('Le robinet est à sec.');
    ($this->interne)()->get(AdressesEcole::maPage($this->site, null))->assertOk()->assertDontSeeText('Demandes en cours (');
});

test('après une précision, l’administration lit que l’école a répondu, et quel jour', function () {
    $this->travelTo('2026-12-20 10:00:00');
    $item = ($this->equipement)('eau');
    $offre = ProgramProposal::factory()->create(['campus_id' => $this->site->id, 'author_id' => $this->direction->user_id, 'membership_id' => $this->direction->id]);
    $offre->forceFill(['status' => 'precision', 'dialogue' => [['geste' => 'preciser', 'texte' => 'Combien de mois ?']]])->save();
    ($this->agir)($item, 'preciser', 'Depuis quand ?');
    $rubrique = AdressesEcole::rubrique($this->site, 'equipements', null);
    ($this->interne)()->get($rubrique)->assertOk()->assertDontSeeText('L’école a répondu');

    $this->travelTo('2026-12-24 10:00:00');
    ($this->agir)($item, 'repondre', 'Depuis lundi.', ecole: true);
    ($this->ecole)()->post(AdressesEcole::formationsAgir($this->site, $offre, $this->direction), ['geste' => 'repondre', 'revision' => $offre->revision, 'message' => 'Six mois.', 'confirmation' => '1'])
        ->assertRedirect()->assertSessionHasNoErrors();
    ($this->interne)()->get($rubrique)->assertOk()->assertSeeTextInOrder(['À relire', 'Reçue le 20 décembre 2026, il y a 4 jours · L’école a répondu le 24 décembre 2026']);
    $this->get(route('admin.formations.site', $this->site))->assertOk()->assertSeeText('L’école a répondu le 24 décembre 2026');

    // Une réponse d'avant n'a pas de date : on ne l'invente pas.
    $item->fresh()->forceFill(['dialogue' => [['geste' => 'preciser', 'texte' => 'Depuis quand ?'], ['geste' => 'repondre', 'texte' => 'Depuis lundi.']]])->save();
    ($this->interne)()->get($rubrique)->assertOk()->assertSeeText('il y a 4 jours · L’école a répondu ·');
    // L'école sait bien qu'elle a répondu.
    ($this->ecole)()->get(AdressesEcole::rubrique($this->site, 'equipements', $this->direction))->assertOk()->assertDontSeeText('L’école a répondu');
});

test('l’école retire sa demande avec les mêmes mots, partout', function () {
    ($this->equipement)('eau');
    ProgramProposal::factory()->create(['campus_id' => $this->site->id, 'author_id' => $this->direction->user_id, 'membership_id' => $this->direction->id]);
    foreach ([AdressesEcole::rubrique($this->site, 'equipements', $this->direction), AdressesEcole::formations($this->site, $this->direction)] as $page) {
        ($this->ecole)()->get($page)->assertOk()->assertSeeText('Retirer cette demande')->assertDontSeeText('Annuler cette démarche');
    }
});

/** « Choisir un état », « La choisir de nouveau », « Dites pourquoi » : une phrase qui commande au lieu de dire ce qui manque. */
function donneUnOrdre(string $message): bool
{
    return preg_match('/(?:^|[.:] )(?:(?:La|Le|En) )?\p{L}{2,}(?:er|ir|dre|ire)\b|\b(?:Dites|Faites)\b/u', $message) === 1;
}

/**
 * Les noms d'un champ, comme ils se lisent : son étiquette, ou les titres des groupes qui le contiennent.
 *
 * @return list<string>
 */
function nomsLusDuChamp(HTMLDocument $page, string $cle): array
{
    $morceaux = explode('.', $cle);
    $base = $morceaux[0];
    $nom = array_shift($morceaux).implode('', array_map(fn (string $m): string => "[{$m}]", $morceaux));
    $noms = [];
    foreach ($page->querySelectorAll('main form [name]') as $champ) {
        $lu = $champ->getAttribute('name');
        if ($champ->getAttribute('type') === 'hidden' || ($lu !== $nom && ! str_starts_with($lu, $base.'['))) {
            continue;
        }
        if ($lu === $nom) {
            $noms[] = ($champ->id ? $page->querySelector('label[for="'.$champ->id.'"]') : null) ?? $champ->closest('label');
        }
        for ($groupe = $champ->closest('fieldset'); $groupe; $groupe = $groupe->parentElement?->closest('fieldset')) {
            $noms[] = $groupe->querySelector('legend');
        }
        $noms[] = $page->querySelector('main h1');
    }

    return array_values(array_unique(array_map(fn (Element $e): string => trim(preg_replace('/\s+/u', ' ', $e->textContent)), array_filter($noms))));
}

/** @return list<string> Les champs dont l'erreur porte un autre nom qu'à l'écran, et les phrases qui donnent un ordre. */
function erreursMalDites(TestResponse $page, Closure $envoyer): array
{
    $document = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    $faux = $lus = [];
    foreach ($document->querySelectorAll('main form [name]') as $champ) {
        $nom = strtok($champ->getAttribute('name'), '[');
        if ($champ->getAttribute('type') !== 'hidden' && ! in_array($champ->tagName, ['BUTTON'], true)) {
            $faux[$nom] = str_repeat('x', 2100);
        }
    }
    $ecarts = [];
    foreach ([$faux, []] as $saisie) {
        $envoyer($saisie);
        $erreurs = data_get(json_decode(json_encode(session('errors')), true) ?? [], 'default.messages') ?? session('errors')?->getBag('default')->messages() ?? [];
        foreach ($erreurs as $cle => $messages) {
            foreach ($messages as $message) {
                $lus[] = $message;
                $noms = nomsLusDuChamp($document, $cle);
                if (preg_match('/\b[Ll][ea] (?:choix du )?(?:champ|case|fichier) (?:« (.+?) »)?/u', $message, $nomme) && ! array_any($noms, fn (string $n): bool => isset($nomme[1]) && str_starts_with($n, $nomme[1]))) {
                    $ecarts[] = "{$cle} : « {$message} » alors que l'écran dit « ".implode(' / ', $noms).' »';
                }
                if (donneUnOrdre($message)) {
                    $ecarts[] = "{$cle} donne un ordre : {$message}";
                }
            }
        }
    }
    expect($lus)->not->toBe([]);

    return $ecarts;
}

test('une erreur de rubrique nomme le champ comme à l’écran et dit ce qui manque', function (bool $ecole) {
    $ecarts = [];
    $mandat = $ecole ? $this->direction : null;
    foreach (array_keys(CampusSectionProposal::RUBRIQUES) as $rubrique) {
        $compte = $ecole ? $this->ecole : $this->interne;
        $page = $compte()->get(AdressesEcole::rubrique($this->site, $rubrique, $mandat))->assertOk();
        foreach (erreursMalDites($page, fn (array $saisie) => $compte()->post(AdressesEcole::rubriqueEnregistrer($this->site, $rubrique, $mandat), $saisie)) as $ecart) {
            $ecarts[] = $rubrique.'.'.$ecart;
        }
    }
    expect(array_values(array_unique($ecarts)))->toBe([]);
})->with(['par l’école' => true, 'par NTanova' => false]);

test('une erreur de formation nomme le champ comme à l’écran et dit ce qui manque', function (bool $ecole) {
    $formation = CampusProgram::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $compte = $ecole ? $this->ecole : $this->interne;
    $faux = array_fill_keys(['titre', 'cycle', 'diplome', 'domaine', 'duree', 'unite', 'serie', 'admission', 'selection', 'emetteur', 'groupe', 'etat', 'debut', 'fin', 'date', 'revoir',
        'motif', 'source_origin', 'source_reference', 'manque', 'origine', 'question', 'suivi'], str_repeat('x', 2100)) + ['rythmes' => ['x'], 'seances' => [['jour' => 'x', 'debut' => 'x', 'fin' => 'x']]];
    $pages = [['creer', null, ''], ['corriger', $formation, ''], ['ajouter_groupe', $formation, ''], ['retirer', $formation, ''], ...($ecole ? [] : [['creer', null, '?question=1']])];
    $ecarts = $lus = [];
    foreach ($pages as [$operation, $cible, $suite]) {
        $adresse = AdressesEcole::formationsPreparer($this->site, $operation, $cible, mandat: $ecole ? $this->direction : null).$suite;
        $preuve = preuveDeFormation($compte()->get($adresse));
        // Une saisie toute fausse, une saisie vide, puis une date juste qui laisse voir les fautes suivantes.
        foreach ([$faux, [], ['date' => ContenuFormation::jour(), 'revoir' => null] + $faux, ['date' => ContenuFormation::jour(), 'source_origin' => 'fondateur', 'source_reference' => 'Appel']] as $saisie) {
            $html = $compte()->post($adresse, ['preuve' => $preuve, 'geste' => $suite ? 'demander' : 'apercu'] + $saisie)->getContent();
            $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
            $etiquettes = array_map(fn (Element $e): string => trim(preg_replace('/\s+/u', ' ', $e->textContent)), iterator_to_array($document->querySelectorAll('main :is(label, legend)')));
            foreach ($document->querySelectorAll('main .erreur') as $erreur) {
                $lus[] = $message = trim($erreur->textContent);
                if (preg_match('/\b[Ll][ea] (?:choix du )?champ (?:« (.+?) »)?/u', $message, $nomme) && ! array_any($etiquettes, fn (string $e): bool => isset($nomme[1]) && str_starts_with($e, $nomme[1]))) {
                    $ecarts[] = "{$operation} : {$message}";
                }
                if (donneUnOrdre($message)) {
                    $ecarts[] = "{$operation} donne un ordre : {$message}";
                }
            }
        }
    }
    expect(array_values(array_unique($ecarts)))->toBe([])->and(count(array_unique($lus)))->toBeGreaterThan(8);
})->with(['par l’école' => true, 'par NTanova' => false]);
