<?php

use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\GovernanceCase;
use App\Models\PublicRequest;
use App\Models\RelayApplication;
use App\Models\RepresentationRequest;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

/*
 * L'accueil de l'administration : ce qui attend NTanova, une demande par ligne, chacune une seule fois.
 */

require_once __DIR__.'/demandes.php';

test('chaque demande est dedans ou dehors, une seule fois, et sous un seul filtre', function (string $source, array $dedans, array $dehors) {
    $agent = agentInterne('fondateur');
    foreach ($dehors as $etat) {
        demandeDe($source, $etat);
    }
    expect(accueilLu(ouvrirEnInterne($agent, route('admin'))))->toBe([
        'nombres' => ['tout' => 0, 'relire' => 0, 'publier' => 0, 'verifier' => 0, 'messages' => 0], 'lignes' => [],
    ]);

    foreach ($dedans as $etat => $filtre) {
        [$cle] = demandeDe($source, $etat);
        $attendues[$filtre][] = $cle;
    }
    $lu = accueilLu(ouvrirEnInterne($agent, route('admin')));
    expect($lu['lignes'])->toEqualCanonicalizing(array_merge(...array_values($attendues)))
        ->and($lu['nombres']['tout'])->toBe(count($dedans))->toBe(array_sum($lu['nombres']) - $lu['nombres']['tout']);
    foreach (['relire', 'publier', 'verifier', 'messages'] as $filtre) {
        $seul = accueilLu(ouvrirEnInterne($agent, route('admin', ['filtre' => $filtre])));
        expect($seul['lignes'])->toEqualCanonicalizing($attendues[$filtre] ?? [])
            ->and($seul['nombres'])->toBe($lu['nombres'])->and($seul['nombres'][$filtre])->toBe(count($attendues[$filtre] ?? []));
    }
})->with([
    'les rubriques' => ['rubriques', ['envoyee' => 'relire', 'precision_interne' => 'relire', 'acceptee' => 'publier', 'confirmee' => 'publier', 'echec' => 'verifier'],
        ['precision', 'a_confirmer', 'sans_reponse', 'refusee', 'retiree', 'diffusee', 'constatee', 'remplacee']],
    'les retraits urgents' => ['urgent', ['envoyee' => 'verifier', 'acceptee' => 'publier', 'echec' => 'verifier'],
        ['precision', 'refusee', 'retiree', 'diffusee', 'constatee', 'remplacee']],
    'les formations' => ['formations', ['preparee' => 'relire', 'recue' => 'relire', 'precision_interne' => 'relire', 'envoyee' => 'relire', 'acceptee' => 'publier', 'confirmee' => 'publier', 'echec' => 'verifier'],
        ['contactee', 'precision', 'a_confirmer', 'sans_reponse', 'refusee', 'retiree', 'diffusee', 'constatee', 'remplacee']],
    'les horaires' => ['horaires', ['envoyee' => 'relire', 'acceptee' => 'publier', 'echec' => 'verifier'],
        ['precision', 'refusee', 'retiree', 'diffusee', 'constatee', 'remplacee']],
    'les accords' => ['accords', ['soumis' => 'relire', 'verifie' => 'publier', 'note_sans_compte' => 'publier', 'echec' => 'verifier'],
        ['note_avec_compte', 'refuse', 'diffuse', 'constate', 'retire', 'remplace']],
    'les premières publications' => ['premiere', ['preparee' => 'relire', 'acceptee' => 'publier', 'echec' => 'verifier'],
        ['publiee', 'constatee', 'refusee', 'retiree', 'remplacee']],
    'les relevés' => ['releves', ['soumis' => 'relire', 'examen' => 'relire'], ['precision', 'refuse', 'retire', 'rattache']],
    'les demandes pour représenter une école' => ['representation', ['envoyee' => 'verifier'], ['precision', 'refusee', 'retiree']],
    'les désaccords sur une direction' => ['gouvernance', ['ouvert' => 'verifier'], ['clos']],
    'l’aide aux comptes' => ['assistance', ['ouverte' => 'verifier', 'transmise' => 'verifier'], ['repondue', 'retiree']],
    'l’aide transmise aux accès' => ['acces', ['transmise' => 'verifier'], ['repondue', 'retiree']],
    'l’aide qu’aucune direction ne peut donner' => ['direction', ['transmise' => 'verifier'], ['repondue', 'retiree']],
    'les candidatures' => ['candidatures', ['attente' => 'verifier'], ['acceptee', 'refusee', 'retiree', 'suspendue']],
    'les messages' => ['contact', ['recue' => 'messages', 'ouverte' => 'messages', 'en_attente' => 'messages'], ['close', 'indesirable']],
    'une école absente' => ['absente', ['recue' => 'messages'], ['indesirable']],
    'une erreur signalée' => ['erreur', ['recue' => 'messages'], ['indesirable']],
    'une demande de retrait' => ['retrait', ['recue' => 'verifier', 'ouverte' => 'verifier'], ['indesirable']],
]);

test('un site fermé ou retiré ne laisse aucune demande sur l’accueil', function () {
    foreach ([['private_status' => 'suspendu'], ['publication' => 'retiree', 'retired_at' => now()]] as $etat) {
        $site = ecoleATraiter();
        rubriqueATraiter('envoyee', ['site' => $site]);
        $mandat = SchoolMembership::query()->where('campus_id', $site->id)->sole();
        formationATraiter('envoyee', ['campus_id' => $site->id, 'membership_id' => $mandat->id]);
        accordATraiter('soumis', ['campus_id' => $site->id, 'membership_id' => $mandat->id]);
        DB::table('campuses')->where('id', $site->id)->update($etat);
    }
    expect(accueilLu(ouvrirEnInterne(agentInterne('fondateur'), route('admin')))['nombres']['tout'])->toBe(0);
});

test('une question sur une page pas encore en ligne se retrouve aussi, sauf quand il ne reste qu’à attendre la page', function () {
    $brouillon = fn (): array => ['campus_id' => Campus::factory()->brouillon()->create()->id];
    foreach ([formationATraiter('preparee', $brouillon()), formationATraiter('recue', $brouillon()), ecriteParNtanova('formations', 'envoyee', $brouillon())] as $item) {
        $attendues[] = 'formations.'.$item->id;
    }
    ecriteParNtanova('formations', 'acceptee', $brouillon());
    $page = ouvrirEnInterne(agentInterne('fondateur'), route('admin'))->assertSeeText('Question à l’école : formation proposée sur ce site');
    expect(accueilLu($page)['lignes'])->toEqualCanonicalizing($attendues);
});

test('« Du côté des écoles » compte seulement ce qui attend une école, et chaque nombre est celui de la liste qu’il ouvre', function () {
    foreach (['rubriques', 'formations'] as $source) {
        ecriteParNtanova($source, 'precision');
        demandeDe($source, 'precision');
        demandeDe($source, 'a_confirmer');
    }
    demandeDe('horaires', 'precision');
    foreach (['preparee', 'contactee', 'contactee', 'recue'] as $etat) {
        formationATraiter($etat);
    }
    $agent = agentInterne('fondateur');
    $doc = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin'))->assertOk()->getContent(), LIBXML_NOERROR);
    $lus = [];
    foreach ($doc->querySelectorAll('.cote-ecoles > p a') as $lien) {
        [$libelle, $nombre] = explode(' : ', trim($lien->textContent));
        $lus[$libelle] = (int) $nombre;
        ouvrirEnInterne($agent, $lien->getAttribute('href'))->assertOk()->assertSeeText($nombre.($nombre < 2 ? ' changement' : ' changements'));
    }
    expect($lus)->toBe(['À confirmer par l’école' => 2, 'Précision demandée' => 3, 'Contact effectué' => 2]);
});

test('un message mis en attente passe après les autres de son groupe, et ne prend le rouge que s’il est le seul retrait', function () {
    $this->travelTo('2026-12-10 10:00');
    $retraitPause = messageATraiter('retrait', 'en_attente');
    $messagePause = messageATraiter('contact', 'en_attente');
    $this->travelTo('2026-12-20 10:00');
    $retrait = retraitUrgent();
    $message = messageATraiter('contact', 'recue');
    $agent = agentInterne('fondateur');
    $lire = function () use ($agent): array {
        $doc = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin'))->assertOk()->getContent(), LIBXML_NOERROR);
        $cles = fn (string $choix): array => array_map(fn ($l) => $l->getAttribute('data-demande'), iterator_to_array($doc->querySelectorAll($choix)));

        return [$cles('main [data-demande]'), $cles('main [data-demande]:has(.pastille-urgent)')];
    };
    expect($lire())->toBe([
        ['rubriques.'.$retrait->id, 'messages.'.$retraitPause->id, 'messages.'.$message->id, 'messages.'.$messagePause->id], ['rubriques.'.$retrait->id],
    ]);
    DB::table('campus_section_proposals')->where('id', $retrait->id)->update(['status' => 'retiree']);
    expect($lire()[1])->toBe(['messages.'.$retraitPause->id]);
});

test('chaque fonction interne voit seulement ce qu’elle peut ouvrir', function (string $role, array $attendues) {
    $toutes = [
        'rubrique à relire' => rubriqueATraiter('envoyee'), 'rubrique à publier' => rubriqueATraiter('acceptee'), 'rubrique en échec' => rubriqueATraiter('echec'),
        'retrait urgent' => retraitUrgent(), 'formation à relire' => formationATraiter('envoyee'), 'formation à publier' => formationATraiter('acceptee'),
        'horaires à relire' => horairesATraiter('envoyee'), 'horaires à publier' => horairesATraiter('acceptee'),
        'accord à relire' => accordATraiter('soumis'), 'accord à publier' => accordATraiter('verifie'),
        'première à relire' => premiereATraiter('preparee'), 'relevé' => SchoolReport::factory()->create(),
        'représentation' => RepresentationRequest::factory()->create(), 'désaccord' => GovernanceCase::factory()->create(),
        'candidature' => RelayApplication::factory()->create(), 'aide' => AccessCase::factory()->create(),
        'aide transmise' => AccessCase::factory()->create(['queue' => 'acces', 'status' => 'transmise']),
        'message' => messageATraiter('contact', 'recue'), 'message de retrait' => messageATraiter('retrait', 'recue'),
    ];
    $noms = [];
    foreach ($toutes as $nom => $item) {
        $noms[$item->getKey()] = $nom;
    }
    $agent = agentInterne($role);
    $lu = accueilLu(ouvrirEnInterne($agent, route('admin')));
    $vues = array_map(fn (string $cle): string => $noms[explode('.', $cle, 2)[1]], $lu['lignes']);

    expect($vues)->toEqualCanonicalizing($attendues === ['*'] ? array_keys($toutes) : $attendues)->and($lu['nombres']['tout'])->toBe(count($vues));

    // Chaque ligne s'ouvre : aucune ne mène à un refus.
    $doc = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin'))->getContent(), LIBXML_NOERROR);
    foreach ($doc->querySelectorAll('main a[href]') as $lien) {
        $adresse = $lien->getAttribute('href');
        if (str_starts_with($adresse, config('app.url'))) {
            ouvrirEnInterne($agent, $adresse)->assertOk();
        }
    }
})->with([
    'le fondateur' => ['fondateur', ['*']],
    'l’administrateur' => ['administrateur', ['*']],
    'le relecteur' => ['relecteur', ['rubrique à relire', 'rubrique en échec', 'retrait urgent', 'formation à relire', 'horaires à relire', 'première à relire']],
    'le décideur' => ['decideur', ['rubrique à relire', 'rubrique en échec', 'retrait urgent', 'formation à relire', 'horaires à relire', 'première à relire', 'accord à relire', 'relevé']],
    'la publication' => ['publication', ['rubrique à publier', 'rubrique en échec', 'formation à publier', 'horaires à publier', 'accord à publier']],
    'la gestion des accès' => ['gestionnaire_acces', ['représentation', 'désaccord', 'candidature', 'aide transmise']],
    'l’assistance' => ['assistance', ['aide']],
]);

test('les retraits passent en premier, puis les corrections, les relevés, les accès, les messages ; les plus anciens d’abord', function () {
    $creer = [
        'message' => fn () => messageATraiter('contact', 'recue'), 'candidature' => fn () => RelayApplication::factory()->create(), 'relevé' => fn () => SchoolReport::factory()->create(),
        'horaires' => fn () => horairesATraiter('envoyee'), 'rubrique' => fn () => rubriqueATraiter('acceptee'), 'accord' => fn () => accordATraiter('soumis'),
        'retrait d’une école' => fn () => retraitUrgent(), 'retrait d’un visiteur' => fn () => messageATraiter('retrait', 'recue'),
    ];
    $noms = [];
    foreach ($creer as $nom => $demande) {
        $this->travel(1)->hours();
        $noms[$demande()->getKey()] = $nom;
    }
    $lignes = accueilLu(ouvrirEnInterne(agentInterne('fondateur'), route('admin')))['lignes'];
    expect(array_map(fn (string $cle): string => $noms[explode('.', $cle, 2)[1]], $lignes))->toBe([
        'retrait d’une école', 'retrait d’un visiteur', 'horaires', 'rubrique', 'accord', 'relevé', 'candidature', 'message',
    ]);
});

test('« depuis quand » compte depuis l’envoi ou la dernière réponse de l’école, jamais depuis un geste de NTanova', function () {
    $this->travelTo('2026-12-01 10:00');
    $confirmee = rubriqueATraiter('a_confirmer');
    foreach (['rubriques' => 'envoyee', 'formations' => 'envoyee', 'horaires' => 'envoyee', 'accords' => 'soumis', 'premiere' => 'preparee', 'releves' => 'soumis', 'assistance' => 'ouverte'] as $source => $etat) {
        $attendent[$source] = demandeDe($source, $etat);
    }
    foreach (['rubriques', 'formations', 'horaires'] as $source) {
        $repondues[$source] = demandeDe($source, 'precision');
    }
    $deNtanova = ecriteParNtanova('rubriques', 'precision');

    $this->travelTo('2026-12-22 10:00');
    $mandat = SchoolMembership::factory()->directeurDuSite($confirmee->campus)->create();
    $confirmee->forceFill(['status' => 'confirmee', 'confirmed_by' => $mandat->user_id, 'membership_id' => $mandat->id, 'membership_revision' => 1])->save();
    $confirmee->tracer($mandat->user, 'confirmer');
    foreach ($repondues as [, $item]) {
        $item->forceFill(['status' => 'envoyee'])->save();
        $item->tracer(User::findOrFail($item->author_id), 'repondre');
    }

    $this->travelTo('2026-12-23 08:00');
    $agent = User::factory()->create();
    foreach (['rubriques', 'formations', 'horaires'] as $source) {
        foreach ([$attendent[$source][1], $repondues[$source][1]] as $item) {
            $item->forceFill(['status' => 'acceptee', 'decided_by' => $agent->id, 'decided_at' => now()])->save();
            $item->tracer($agent, 'approuver');
        }
    }
    $attendent['accords'][1]->forceFill(['status' => 'verifie', 'verified_by' => $agent->id, 'verified_at' => now()])->save();
    $attendent['releves'][1]->forceFill(['status' => 'examen'])->save();
    $attendent['assistance'][1]->forceFill(['status' => 'transmise', 'queue' => 'acces'])->save();
    $deNtanova->forceFill(['status' => 'envoyee'])->save();
    $deNtanova->tracer(User::findOrFail($deNtanova->author_id), 'repondre');

    $doc = HTMLDocument::createFromString(ouvrirEnInterne(agentInterne('fondateur'), route('admin'))->assertOk()->getContent(), LIBXML_NOERROR);
    $attente = fn (string $id): string => $doc->querySelector('[data-demande$=".'.$id.'"] .ligne-lieu')->textContent;
    foreach ([...array_column($attendent, 1), $deNtanova] as $item) {
        expect($attente($item->id))->toStartWith('Il y a 22 jours', $item::class);
    }
    foreach ([...array_column($repondues, 1), $confirmee] as $item) {
        expect($attente($item->id))->toStartWith('Hier', $item::class);
    }
});

test('une ligne se comprend sans l’ouvrir : qui, quoi, où ; ni contact, ni personne citée, et rien n’est marqué comme lu', function () {
    $ecrire = fn (string $nature, array $contenu): PublicRequest => PublicRequest::factory()->create(['kind' => $nature, 'reply_channel' => 'email', 'reply_state' => 'a_faire',
        'versions' => [1 => ['content' => ['origine' => 'direct', 'reponse' => 'email', 'coordonnee' => 'privee@exemple.test', 'nomPersonne' => 'NOM-DU-VISITEUR'] + $contenu, 'received_at' => now()->toIso8601String(), 'late' => false]]]);
    $attendues = [
        'messages.'.$ecrire('contact', ['message' => "Je cherche\nun cours de couture ".str_repeat('le week-end ', 20).'FIN-DU-MESSAGE'])->id => ['Message reçu', '« Je cherche un cours de couture le week-end', '… »'],
        'messages.'.$ecrire('absente', ['nomEcole' => 'École Les Hirondelles', 'ville' => 'Oyo', 'repere' => 'Près du pont'])->id => ['École Les Hirondelles', 'Une école absente de l’annuaire', 'Près du pont · Oyo'],
        'messages.'.$ecrire('erreur', ['nomEcole' => 'École du Lac', 'information' => 'frais', 'correction' => 'Le prix a changé.'])->id => ['École du Lac', 'Erreur signalée, frais : « Le prix a changé. »'],
        'messages.'.$ecrire('retrait', ['nomEcole' => 'École du Port', 'aRetirer' => 'tel', 'precision' => 'PRECISION-PRIVEE'])->id => ['École du Port', 'À retirer de la page : un numéro de téléphone'],
        'messages.'.$ecrire('retrait', ['nomEcole' => 'École du Parc', 'aRetirer' => 'fiche'])->id => ['École du Parc', 'À retirer de la page : la page entière'],
        'candidatures.'.RelayApplication::factory()->create(['user_id' => User::factory()->create(['name' => 'Nadia Exemple'])->id])->id => ['Nadia Exemple', 'Candidature de relais : veut visiter des écoles'],
        'releves.'.SchoolReport::factory()->create(['school_name' => 'École Les Lauriers', 'origin' => 'relais', 'city' => null, 'district' => null,
            'evidence' => ['repere' => 'Portail vert, en face de la pharmacie', 'contactNom' => 'NOM-PRIVE', 'numeroEnseigne' => '242069999999', 'remarque' => 'NOTE-PRIVEE']])->id => ['École Les Lauriers', 'Relevé de terrain', 'Portail vert, en face de la pharmacie'],
        'releves.'.SchoolReport::factory()->create(['evidence' => ['repere' => 'REPERE-INUTILE']])->id => ['Tié-Tié · Pointe-Noire'],
    ];
    $aide = AccessCase::factory()->create();
    $avant = DB::table('activity_log')->count();
    $page = ouvrirEnInterne(agentInterne('administrateur'), route('admin'))->assertOk()
        ->assertDontSee(['privee@exemple.test', 'NOM-DU-VISITEUR', 'FIN-DU-MESSAGE', 'PRECISION-PRIVEE', 'NOM-PRIVE', '242069999999', 'NOTE-PRIVEE', 'REPERE-INUTILE', $aide->user->email]);
    $doc = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    foreach ($attendues as $cle => $mots) {
        expect(preg_replace('/\s+/u', ' ', $doc->querySelector('[data-demande="'.$cle.'"]')->textContent))->toContain(...$mots);
    }
    expect(PublicRequest::query()->whereNotNull('opened_at')->count())->toBe(0)->and(DB::table('activity_log')->count())->toBe($avant);
});

test('seuls l’administrateur et le fondateur trouvent un message dans la liste, avec ses premiers mots', function () {
    messageATraiter('contact', 'recue');
    foreach (['fondateur', 'administrateur'] as $role) {
        ouvrirEnInterne(agentInterne($role), route('admin'))->assertOk()->assertSee('« Question fictive »');
    }
    foreach (['relecteur', 'decideur', 'publication', 'gestionnaire_acces', 'assistance'] as $role) {
        ouvrirEnInterne(agentInterne($role), route('admin'))->assertOk()->assertDontSee('Question fictive')->assertDontSeeText('Un message pour NTanova');
    }
});

test('vingt messages, candidatures et relevés ne coûtent pas une requête de plus que trois', function () {
    $agent = agentInterne('administrateur');
    $mesurer = function (int $fois) use ($agent): int {
        for ($i = 0; $i < $fois; $i++) {
            [messageATraiter('contact', 'recue'), RelayApplication::factory()->create(), SchoolReport::factory()->create()];
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        ouvrirEnInterne($agent, route('admin'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $trois = $mesurer(1);
    expect($mesurer(5))->toBe($trois)->toBeLessThanOrEqual(41);
});

test('quand une autre personne doit décider, la ligne le dit et ne propose pas de décider', function () {
    $agent = agentInterne('administrateur');
    $site = ecoleATraiter();
    $sienne = rubriqueATraiter('envoyee', ['section' => 'admissions', 'payload' => ['avant' => null, 'apres' => ['admissions_note' => 'Sur dossier.', 'admissions_stated_on' => '2026-12-01']], 'site' => $site, 'author_id' => $agent->id, 'membership_id' => null, 'membership_revision' => null, 'confirmed_by' => null]);
    $candidature = RelayApplication::factory()->create(['user_id' => $agent->id]);
    $autre = rubriqueATraiter('envoyee');
    $doc = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin'))->assertOk()->getContent(), LIBXML_NOERROR);
    $ligne = fn (string $cle): string => $doc->querySelector('[data-demande="'.$cle.'"]')->textContent;
    expect($ligne('rubriques.'.$sienne->id))->toContain('Une autre personne doit décider')
        ->and($ligne('candidatures.'.$candidature->id))->toContain('Une autre personne doit décider')
        ->and($ligne('rubriques.'.$autre->id))->not->toContain('Une autre personne');
});

test('un seul rouge : le premier retrait de la liste entière, même sous un filtre', function () {
    $this->travelTo('2026-12-20 10:00');
    $premier = retraitUrgent();
    $this->travelTo('2026-12-21 10:00');
    $accepte = retraitUrgent('acceptee');
    messageATraiter('retrait', 'recue');
    $agent = agentInterne('fondateur');
    $rouges = function (array $filtre) use ($agent): array {
        $doc = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin', $filtre))->assertOk()->getContent(), LIBXML_NOERROR);

        return array_map(fn ($l) => $l->getAttribute('data-demande'), iterator_to_array($doc->querySelectorAll('main [data-demande]:has(.pastille-urgent)')));
    };
    expect($rouges([]))->toBe(['rubriques.'.$premier->id])
        ->and($rouges(['filtre' => 'verifier']))->toBe(['rubriques.'.$premier->id])
        // Le premier retrait n'est pas sous ce filtre : celui-ci reste jaune.
        ->and($rouges(['filtre' => 'publier']))->toBe([])
        ->and(accueilLu(ouvrirEnInterne($agent, route('admin', ['filtre' => 'publier'])))['lignes'])->toBe(['rubriques.'.$accepte->id]);
});

test('cinq cents demandes : le nombre est juste, la suite s’ouvre, et la page ne coûte pas une requête de plus', function () {
    $modele = rubriqueATraiter('envoyee');
    $ajouter = function (int $nombre) use ($modele): void {
        $ligne = (array) DB::table('campus_section_proposals')->find($modele->id);
        $lignes = [];
        for ($i = 0; $i < $nombre; $i++) {
            $lignes[] = ['id' => (string) Str::uuid7(), 'created_at' => now()->addMinutes($i + 1)] + $ligne;
        }
        foreach (array_chunk($lignes, 100) as $lot) {
            DB::table('campus_section_proposals')->insert($lot);
        }
    };
    $agent = agentInterne('fondateur');
    $ouvrir = function (array $adresse = []) use ($agent): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = ouvrirEnInterne($agent, route('admin', $adresse));
        $requetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$requetes, accueilLu($page), $page];
    };
    $ajouter(4);
    [$avecCinq, $cinq] = $ouvrir();
    $ajouter(495);
    [$avecCinqCents, $cinqCents, $page] = $ouvrir();

    expect($cinq['nombres']['tout'])->toBe(5)->and($cinqCents['nombres']['tout'])->toBe(500)->and($cinqCents['nombres']['relire'])->toBe(500)
        ->and(count($cinqCents['lignes']))->toBeLessThanOrEqual(25)->and($avecCinqCents)->toBe($avecCinq)->toBeLessThanOrEqual(41);
    $vues = $cinqCents['lignes'];
    $page->assertSee('page=2');
    [, $suite] = $ouvrir(['page' => 2, 'filtre' => 'relire']);
    expect($suite['lignes'])->not->toBeEmpty()->and(array_intersect($vues, $suite['lignes']))->toBe([]);
    [, $derniere] = $ouvrir(['page' => (int) ceil(500 / count($vues))]);
    expect($derniere['lignes'])->not->toBeEmpty();
});

test('rien à traiter : un vrai écran, et un filtre vide dit où regarder', function () {
    $agent = agentInterne('fondateur');
    ouvrirEnInterne($agent, route('admin'))->assertOk()->assertSeeText('Tout est à jour')->assertSee(route('admin.catalogue.index'));
    messageATraiter('contact', 'recue');
    ouvrirEnInterne($agent, route('admin', ['filtre' => 'publier']))->assertOk()->assertDontSeeText('Tout est à jour')->assertSeeText('Rien à publier');
    ouvrirEnInterne($agent, route('admin', ['filtre' => 'ailleurs']))->assertSessionHasErrors('filtre');
});

test('l’accueil ne garde que la journée : un titre comme au menu, moins de vingt liens hors de la liste', function () {
    foreach (range(1, 4) as $i) {
        rubriqueATraiter('envoyee');
        messageATraiter('contact', 'recue');
    }
    $doc = HTMLDocument::createFromString(ouvrirEnInterne(agentInterne('fondateur'), route('admin'))->assertOk()->getContent(), LIBXML_NOERROR);
    // Les filtres et la demande ouverte font partie de la liste ; le reste mène ailleurs.
    $hors = array_filter(iterator_to_array($doc->querySelectorAll('a[href]')), fn ($lien) => $lien->closest('[data-demande], .filtres, [data-ouverte]') === null);
    expect(trim($doc->querySelector('main h1')->textContent))->toBe('À traiter')->and($doc->querySelectorAll('[data-demande]')->length)->toBe(8)->and(count($hors))->toBeLessThan(20);
});

test('« Chercher une école » ouvre le catalogue, seulement pour qui peut l’ouvrir', function () {
    $site = ecoleATraiter();
    $doc = HTMLDocument::createFromString(ouvrirEnInterne(agentInterne('decideur'), route('admin'))->assertOk()->getContent(), LIBXML_NOERROR);
    $recherche = $doc->querySelector('form[role="search"]');
    expect($recherche->getAttribute('action'))->toBe(route('admin.catalogue.index'))->and($recherche->querySelector('input[name="recherche"]'))->not->toBeNull();
    ouvrirEnInterne(agentInterne('decideur'), route('admin.catalogue.index', ['recherche' => $site->public_number]))->assertOk()->assertSeeText($site->institution->name);
    // Écrit comme l'écran l'affiche, ou comme on le tape.
    ecoleATraiter();
    foreach (['nº ', 'n° ', 'Nº', 'no ', "nº\u{a0}", '  '] as $devant) {
        ouvrirEnInterne(agentInterne('decideur'), route('admin.catalogue.index', ['recherche' => $devant.$site->public_number]))->assertOk()->assertSeeText('1 lieu')->assertSeeText($site->institution->name);
    }
    foreach (['relecteur', 'publication', 'gestionnaire_acces', 'assistance'] as $role) {
        ouvrirEnInterne(agentInterne($role), route('admin'))->assertOk()->assertDontSee('role="search"', false);
    }
});

test('ce qui manque aux écoles se retrouve dans le catalogue, un filtre par manque', function () {
    $complete = ecoleATraiter(['shifts' => ['matin'], 'latitude' => -4.8, 'longitude' => 11.8]);
    CampusCycle::factory()->create(['campus_id' => $complete->id, 'cycle' => 'primaire']);
    CampusFee::factory()->create(['campus_id' => $complete->id, 'cycle' => 'primaire']);
    $vide = ecoleATraiter();
    // Le soir n'est écrit que dans un groupe, le prix que dans un accord ; un accord fini ne montre plus rien.
    $autrement = ecoleATraiter();
    CampusCycle::factory()->create(['campus_id' => $autrement->id, 'cycle' => 'autre_formation']);
    CampusProgram::factory()->create(['campus_id' => $autrement->id, 'sessions' => [['code' => 'G1', 'slots' => [['day' => 1, 'start' => '18:00', 'end' => '20:00']]]]]);
    accordATraiter('constate', ['campus_id' => $autrement->id, 'section' => 'frais', 'payload' => ['tarifs' => [], 'fin' => null]]);
    accordATraiter('constate', ['campus_id' => $vide->id, 'section' => 'frais', 'payload' => ['tarifs' => [], 'fin' => '2020-01-01']]);
    $brouillon = Campus::factory()->brouillon()->create();
    $agent = agentInterne('decideur');
    $trouvees = function (string $liste) use ($agent): array {
        // Le lien garde la recherche en cours, pour y revenir.
        $doc = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin.catalogue.index', ['liste' => $liste]))->assertOk()->getContent(), LIBXML_NOERROR);
        $ids = [];
        foreach ($doc->querySelectorAll('main [data-ecole]') as $lien) {
            $ids[] = Campus::query()->get()->first(fn (Campus $site): bool => route('admin.catalogue.site', ['site' => $site, 'ecoles' => ['liste' => $liste]]) === $lien->getAttribute('href'))?->id;
        }

        return $ids;
    };
    expect($trouvees('horaires'))->toBe([$vide->id])->and($trouvees('prix'))->toBe([$vide->id])
        ->and($trouvees('position'))->toEqualCanonicalizing([$vide->id, $autrement->id])
        ->and($trouvees('cycle'))->toContain($brouillon->id, $vide->id)->and($trouvees('confirmees'))->toBe([]);
    ouvrirEnInterne($agent, route('admin.catalogue.index', ['liste' => 'ailleurs']))->assertSessionHasErrors('liste');
});

test('un accord fini ou presque fini se lit en haut des accords', function () {
    $dans = fn (int $jours): string => now('Africa/Brazzaville')->addDays($jours)->toDateString();
    foreach ([-2, 10, 60] as $jours) {
        accordATraiter('constate', ['section' => 'frais', 'payload' => ['tarifs' => [], 'fin' => $dans($jours)]]);
    }
    foreach (['decideur', 'publication'] as $role) {
        ouvrirEnInterne(agentInterne($role), route('admin.accords'))->assertOk()->assertSeeText('À renouveler (2)')
            ->assertSeeTextInOrder(['la page ne le montre plus', 'finit le']);
    }
});
