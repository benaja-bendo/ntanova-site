<?php

use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\RelayApplication;
use App\Models\RepresentationRequest;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

/*
 * Une demande ouverte dit toujours la suite : un bouton qui marche, un conflit expliqué, ou qui doit agir. La ligne dit la même chose.
 */

require_once __DIR__.'/demandes.php';

/** Toutes les demandes de la liste ; celles que NTanova peut écrire le sont par cette personne, ou par une autre. */
function demandesCroisees(User $auteur, bool $compte): void
{
    $site = function (bool $brouillon = false) use ($compte): Campus {
        $site = $brouillon ? Campus::factory()->brouillon()->create() : ecoleATraiter();
        if ($compte && ! $brouillon) {
            SchoolMembership::factory()->directeurDuSite($site)->create();
        }

        return $site;
    };
    $acces = ['payload' => ['avant' => null, 'apres' => ['admissions_note' => 'Sur dossier.', 'admissions_stated_on' => '2026-12-01']], 'section' => 'admissions'];
    foreach (['envoyee', 'precision', 'acceptee'] as $etat) {
        ecriteParNtanova('rubriques', $etat, ['site' => $site(), 'author_id' => $auteur->id]);
        ecriteParNtanova('rubriques', $etat, ['site' => $site(), 'author_id' => $auteur->id] + $acces);
        ecriteParNtanova('rubriques', $etat, ['site' => $site(true), 'author_id' => $auteur->id] + $acces);
        ecriteParNtanova('rubriques', $etat, ['site' => $site(true), 'author_id' => $auteur->id]);
        ecriteParNtanova('formations', $etat, ['campus_id' => $site()->id, 'author_id' => $auteur->id]);
    }
    foreach (['preparee', 'recue'] as $etat) {
        formationATraiter($etat, ['campus_id' => $site()->id, 'author_id' => $auteur->id]);
    }
    premiereATraiter('preparee')->forceFill(['author_id' => $auteur->id])->save();
    DB::table('publication_agreements')->where('id', accordNoteATraiter(false)->id)->update(['author_id' => $auteur->id]);
    // Une personne de l'administration peut aussi avoir un accès dans une école, ou demander quelque chose pour elle-même.
    foreach (['rubriques' => ['envoyee', 'acceptee', 'confirmee', 'echec'], 'urgent' => ['envoyee', 'acceptee'], 'formations' => ['envoyee', 'acceptee', 'confirmee'],
        'horaires' => ['envoyee', 'acceptee'], 'accords' => ['soumis', 'verifie']] as $source => $etats) {
        foreach ($etats as $etat) {
            [, $item] = demandeDe($source, $etat);
            DB::table($item->getTable())->where('id', $item->id)->update(['author_id' => $auteur->id]);
        }
    }
    SchoolReport::factory()->create(['author_id' => $auteur->id]);
    RepresentationRequest::factory()->create(['user_id' => $auteur->id]);
    RelayApplication::factory()->create(['user_id' => $auteur->id]);
    AccessCase::factory()->create(['user_id' => $auteur->id]);
    messageATraiter('contact', 'recue');
}

test('une demande ouverte a un bouton qui marche, un conflit expliqué, ou une phrase qui dit qui doit agir', function (string $role, bool $sienne, bool $compte) {
    $agent = agentInterne($role);
    demandesCroisees($sienne ? $agent : User::factory()->create(), $compte);
    $lire = fn (array $adresse): HTMLDocument => HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin', $adresse))->assertOk()->getContent(), LIBXML_NOERROR);
    $cles = [];
    for ($page = 1; $page < 4; $page++) {
        foreach ($lire(['page' => $page])->querySelectorAll('main [data-demande]') as $ligne) {
            $cles[$ligne->getAttribute('data-demande')] = [$page, trim($ligne->querySelector('[data-attend]')->textContent ?? '')];
        }
    }
    expect($cles)->not->toBeEmpty();

    $fautes = [];
    foreach ($cles as $cle => [$page, $surLaLigne]) {
        [$source, $id] = explode('.', $cle, 2);
        $table = ['rubriques' => 'campus_section_proposals', 'formations' => 'program_proposals', 'horaires' => 'page_proposals', 'accords' => 'publication_agreements'][$source] ?? null;
        $nom = $source.' '.($table ? DB::table($table)->where('id', $id)->value('status') : '');
        $ouverte = $lire(['page' => $page, 'demande' => $cle])->querySelector('main [data-ouverte="'.$cle.'"]');
        $bouton = $ouverte->querySelector('[data-principal]');
        $phrase = trim($ouverte->querySelector('[data-attend]')->textContent ?? '');
        $conflit = $ouverte->querySelector('[data-conflit]') !== null;
        if (($bouton !== null) + ($phrase !== '') + $conflit !== 1) {
            $fautes[] = "{$nom} : ".($bouton ? 'bouton ' : '').$phrase.($conflit ? ' conflit' : '');
        }
        if (! $conflit && $phrase !== $surLaLigne) {
            $fautes[] = "{$nom} : la ligne dit « {$surLaLigne} », la demande « {$phrase} »";
        }
        if ($bouton === null) {
            continue;
        }
        if (($lien = $bouton->querySelector('a')) !== null) {
            $reponse = ouvrirEnInterne($agent, $lien->getAttribute('href'));
        } else {
            $envoi = ['message' => 'Voici la réponse.', 'motif' => 'Vérifié.', 'confirmer' => '1', 'canal' => 'appel', 'date' => now()->toDateString(), 'effectue' => '1'];
            foreach ($bouton->querySelectorAll('input[type="hidden"]') as $champ) {
                $envoi[$champ->getAttribute('name')] = $champ->getAttribute('value');
            }
            $this->travel(5)->seconds();
            DB::beginTransaction();
            $reponse = $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post($bouton->getAttribute('action'), $envoi);
            DB::rollBack();
        }
        if ($reponse->status() >= 400) {
            $fautes[] = "{$nom} : le bouton « ".trim($bouton->querySelector('a, button')->textContent).' » répond '.$reponse->status();
        }
    }
    expect(array_values(array_unique($fautes)))->toBe([]);
})->with(['fondateur', 'administrateur', 'relecteur', 'decideur', 'publication'])
    ->with(['écrite par elle' => true, 'écrite par une autre' => false])->with(['école avec un compte' => true, 'école sans compte' => false]);

test('le fondateur sait comment sortir d’une formation qu’il a écrite et qu’il ne peut pas accepter lui-même', function () {
    $agent = agentInterne('fondateur');
    $item = ecriteParNtanova('formations', 'envoyee', ['author_id' => $agent->id]);
    ouvrirEnInterne($agent, route('admin', ['demande' => 'formations.'.$item->id]))->assertOk()
        ->assertSeeText('Une autre personne doit décider. Tu peux aussi annuler cette démarche, puis refaire la modification et la publier toi-même.')
        ->assertSeeText('Annuler cette démarche')->assertDontSeeText('Accepter');
});

test('savoir qui doit agir ne coûte pas une requête de plus quand les écoles sont nombreuses', function () {
    $agent = agentInterne('fondateur');
    $ajouter = function (int $nombre) use ($agent): void {
        for ($i = 0; $i < $nombre; $i++) {
            ecriteParNtanova('rubriques', 'envoyee', ['site' => ecoleATraiter(), 'author_id' => $agent->id]);
        }
    };
    $mesurer = function () use ($agent): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ouvrirEnInterne($agent, route('admin'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $ajouter(2);
    $deux = $mesurer();
    $ajouter(13);
    // Deux lectures fixes de plus : les accords qui attendent une deuxième personne, et les mots retirés pour la demande ouverte.
    expect($mesurer())->toBe($deux)->toBeLessThanOrEqual(47);
});
