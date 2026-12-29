<?php

use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Formations\PublierFormation;
use App\Actions\Formations\SuivreFormation;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Gouvernance\TraiterLitige;
use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\BrouillonDeFrais;
use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\ConfirmerFiche;
use App\Actions\Pages\NoterOui;
use App\Actions\Pages\PublierBrouillon;
use App\Actions\Pages\PublierHoraires;
use App\Actions\Pages\TraiterProposition;
use App\Actions\Pilotage\RubriquesDuDossier;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\ModePublication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusSectionProposal;
use App\Models\GovernanceCase;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

require_once dirname(__DIR__).'/Admin/demandes.php';

/*
 * Pendant un désaccord sur qui dirige une école, tout attend, sauf cacher une information en urgence.
 * Chaque voie qui fait paraître quelque chose est jouée deux fois : pendant le désaccord, rien ne bouge en base ; une fois
 * clos, le même geste passe. La preuve ne tient donc pas à un droit manquant ni à un jeu d'essai mal fait.
 */

const DESACCORD = 'Un désaccord est ouvert sur cette école';

const ATTEND_ECOLE = 'Votre demande est bien reçue. NTanova vérifie d’abord qui représente votre école.';

/** Le désaccord porte sur tout l'établissement, sur ce site, ou sur un autre site de la même école : c'est toujours la même école. */
function desaccordSur(Campus $site, string $portee = 'école'): GovernanceCase
{
    return GovernanceCase::factory()->create(['institution_id' => $site->institution_id, 'reason' => 'Motif privé du désaccord', 'campus_id' => match ($portee) {
        'école' => null, 'ce site' => $site->id,
        'un autre site' => Campus::factory()->publiee()->create(['institution_id' => $site->institution_id, 'public_number' => $site->public_number ? $site->public_number + 9000 : 749999, 'public_slug' => 'annexe', 'label' => 'Annexe'])->id,
    }]);
}

function clore(GovernanceCase $cas): void
{
    $cas->forceFill(['closed_at' => now(), 'closed_by' => User::factory()->create()->id, 'decision' => 'Réglé'])->save();
}

/** Tout ce qu'une publication écrirait pour cette école. */
function traceDe(Campus $site): string
{
    $lignes = ['campuses' => DB::table('campuses')->where('institution_id', $site->institution_id)->orderBy('id')->get(), 'institutions' => DB::table('institutions')->where('id', $site->institution_id)->get()];
    foreach (['campus_section_proposals', 'program_proposals', 'page_proposals', 'publication_agreements', 'campus_publication_proposals', 'page_confirmations', 'publication_decisions', 'campus_programs'] as $table) {
        $lignes[$table] = DB::table($table)->where('campus_id', $site->id)->orderBy('id')->get();
    }

    return json_encode($lignes, JSON_THROW_ON_ERROR);
}

/** @return array{Campus, Closure} Une école prête, et le geste qui ferait paraître quelque chose. */
function voieDePublication(string $voie): array
{
    $fondateur = agentInterne('fondateur');
    // Le lieu ne regarde que ce site : l'autorisation ne dépend pas du nombre de sites de l'école.
    $lieu = ['section' => 'localisation', 'payload' => ['avant' => null, 'apres' => ['city' => 'Pointe-Noire', 'district' => 'Tié-Tié', 'neighbourhood' => null, 'landmark' => 'Face au marché', 'latitude' => null, 'longitude' => null]]];
    $rubrique = fn (string $etat): array => [($item = rubriqueATraiter($etat, $lieu))->campus, $item];
    $formation = fn (string $etat): array => [($item = formationATraiter($etat))->campus, $item];
    $horaires = fn (string $etat): array => [($item = horairesATraiter($etat))->campus, $item];
    $accord = fn (string $etat): array => [($item = accordATraiter($etat))->campus, $item];
    switch ($voie) {
        case 'une rubrique acceptée avant':
            [$site, $item] = $rubrique('acceptee');

            return [$site, fn () => app(PublierRubrique::class)->handle($fondateur, $site->id, $item->id, 1)];
        case 'une rubrique confirmée par l’école avant':
            [$site, $item] = $rubrique('confirmee');

            return [$site, fn () => app(PublierRubrique::class)->handle($fondateur, $site->id, $item->id, 1)];
        case 'accepter une rubrique':
            [$site, $item] = $rubrique('envoyee');

            return [$site, fn () => app(SuivreRubrique::class)->agir($fondateur, $site->id, $item->id, null, ['geste' => 'approuver', 'revision' => 1])];
        case 'une rubrique publiée par le fondateur seul':
            $item = ecriteParNtanova('rubriques', 'envoyee', ['author_id' => $fondateur->id] + $lieu);

            return [$item->campus, fn () => app(PublierRubrique::class)->publierParFondateur($fondateur, $item->campus_id, $item->id, 1, 'Relu sur place')];
        case 'une rubrique écrite avant le compte de l’école, envoyée à l’école':
            $item = ecriteParNtanova('rubriques', 'envoyee', ['author_id' => $fondateur->id] + $lieu);
            SchoolMembership::factory()->directeurDuSite($item->campus)->create();

            return [$item->campus, fn () => app(SuivreRubrique::class)->agir($fondateur, $item->campus_id, $item->id, null, ['geste' => 'transmettre', 'revision' => 1])];
        case 'une formation acceptée avant':
            [$site, $item] = $formation('acceptee');

            return [$site, fn () => app(PublierFormation::class)->handle($fondateur, $site->id, $item->id, 1)];
        case 'accepter une formation':
            [$site, $item] = $formation('envoyee');

            return [$site, fn () => app(SuivreFormation::class)->agir($fondateur, $site->id, $item->id, null, ['geste' => 'approuver', 'revision' => 1])];
        case 'une formation publiée par le fondateur seul':
            $site = ecoleATraiter();
            CampusCycle::factory()->for($site)->create(['cycle' => 'technique']);
            $dossier = app(ProposerFormation::class)->ouvrir($fondateur, $site, null, 'creer', null, null, null);
            $apercu = app(ProposerFormation::class)->apercu($dossier, ['preuve' => app(ProposerFormation::class)->formulaire($dossier), 'titre' => 'Ébénisterie', 'cycle' => 'technique',
                'date' => ContenuFormation::jour(), 'source_origin' => 'fondateur', 'source_reference' => 'Appel avec le responsable'], usage: 'publication');

            return [$site, fn () => app(PublierFormation::class)->publierParFondateur($fondateur, $site->id, $apercu['preuve'])];
        case 'des horaires acceptés avant':
            [$site, $item] = $horaires('acceptee');

            return [$site, fn () => app(PublierHoraires::class)->handle($fondateur, $item->id, 1)];
        case 'accepter des horaires':
            [$site, $item] = $horaires('envoyee');

            return [$site, fn () => app(TraiterProposition::class)->handle($fondateur, $item->id, 'approuver', 1)];
        case 'un accord accepté avant':
            [$site, $item] = $accord('verifie');

            return [$site, fn () => app(AccordDePublication::class)->traiter($fondateur, $item->id, 'publier', 1)];
        case 'accepter un accord':
            [$site, $item] = $accord('soumis');

            return [$site, fn () => app(AccordDePublication::class)->traiter($fondateur, $item->id, 'verifier', 1)];
        case 'un accord noté par NTanova':
            $item = accordNoteATraiter(false);

            return [$item->campus, fn () => app(AccordDePublication::class)->traiter($fondateur, $item->id, 'publier', 1)];
        case 'un accord noté, puis confirmé par l’école':
            $item = accordNoteATraiter(true);
            $mandat = SchoolMembership::query()->where('campus_id', $item->campus_id)->sole();
            app(AccordDePublication::class)->confirmer($mandat->user, $mandat->id, $item->campus_id, $item->section, $item->id, 1);

            return [$item->campus, fn () => app(AccordDePublication::class)->traiter($fondateur, $item->id, 'publier', 2)];
        case 'la première page, relue par une deuxième personne':
        case 'la première page, par le fondateur seul':
            $site = Campus::factory()->brouillon()->create(['city' => 'Dolisie']);
            $site->institution->update(['name' => 'École fictive du Fleuve', 'kind' => 'privee']);
            CampusCycle::factory()->for($site)->create(['cycle' => 'primaire']);
            $page = app(PublierBrouillon::class)->preparer($fondateur, $site->id, ['source_origin' => 'relais', 'source_label' => 'Relevé fictif', 'source_reference' => 'Relevé 1', 'scope_note' => 'Page entière', 'reason' => 'Première page', 'propositions' => []]);
            $seul = $voie === 'la première page, par le fondateur seul';
            $agent = $seul ? $fondateur : agentInterne('administrateur');

            return [$site, fn () => app(PublierBrouillon::class)->deciderEtPublier($agent, $page->id, $page->revision, $seul)];
        case 'la réouverture d’une page retirée':
            $site = ecoleATraiter(['publication' => 'retiree', 'retired_at' => now()]);

            return [$site, fn () => app(ChangerPublication::class)->handle($fondateur, $site->id, $site->page_version ?? 0, 'On reprend', false)];
        case 'la page confirmée par la direction':
            $site = ecoleATraiter();
            $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();

            return [$site, fn () => app(ConfirmerFiche::class)->handle($mandat->user, $mandat->id, $site->id, app(ConfirmerFiche::class)->empreinte($site->fresh()))];
        case 'le oui de l’école, noté par NTanova':
            $site = ecoleATraiter();

            return [$site, fn () => app(NoterOui::class)->noter($fondateur, $site->id, ['preuve' => app(NoterOui::class)->preuve($site->fresh(), $fondateur), 'relue' => '1',
                'oui_le' => now('Africa/Brazzaville')->toDateString(), 'oui_qui' => 'directeur', 'oui_canal' => 'appel'])];
        case 'une information cachée, remise en ligne par un refus':
            $item = retraitUrgent();

            return [$item->campus, fn () => app(SuivreRubrique::class)->agir($fondateur, $item->campus_id, $item->id, null, ['geste' => 'refuser', 'revision' => 1, 'message' => 'Le numéro est bon.'])];
        case 'une information cachée, remise en ligne par l’école':
            $item = retraitUrgent();

            return [$item->campus, fn () => app(SuivreRubrique::class)->agir(User::findOrFail($item->author_id), $item->campus_id, $item->id, $item->membership_id, ['geste' => 'annuler', 'revision' => 1])];
    }
    throw new LogicException($voie);
}

dataset('voies de publication', array_combine($voies = [
    'une rubrique acceptée avant', 'une rubrique confirmée par l’école avant', 'accepter une rubrique', 'une rubrique publiée par le fondateur seul',
    'une rubrique écrite avant le compte de l’école, envoyée à l’école',
    'une formation acceptée avant', 'accepter une formation', 'une formation publiée par le fondateur seul',
    'des horaires acceptés avant', 'accepter des horaires',
    'un accord accepté avant', 'accepter un accord', 'un accord noté par NTanova', 'un accord noté, puis confirmé par l’école',
    'la première page, relue par une deuxième personne', 'la première page, par le fondateur seul', 'la réouverture d’une page retirée',
    'la page confirmée par la direction', 'le oui de l’école, noté par NTanova',
    'une information cachée, remise en ligne par un refus', 'une information cachée, remise en ligne par l’école',
], $voies));

beforeEach(function () {
    Notification::fake();
});

test('pendant un désaccord, rien ne paraît ni ne s’accepte par aucune voie ; une fois clos, le même geste passe', function (string $voie, string $portee) {
    [$site, $agir] = voieDePublication($voie);
    $cas = desaccordSur($site, $portee);
    $avant = traceDe($site);

    $refus = null;
    try {
        $agir();
    } catch (ValidationException $erreur) {
        $refus = implode(' ', $erreur->validator->errors()->all());
    }
    expect($refus)->not->toBeNull("$voie passe pendant le désaccord")->toMatch('/désaccord est ouvert|qui représente votre école/')->not->toContain('litige')->not->toContain('Motif privé')
        ->and(traceDe($site))->toBe($avant);

    clore($cas);
    $agir();
    expect(traceDe($site))->not->toBe($avant);
})->with('voies de publication')->with(['école', 'un autre site']);

test('un désaccord sur une autre école ne bloque rien ici', function (string $voie) {
    [$site, $agir] = voieDePublication($voie);
    desaccordSur(ecoleATraiter());
    $avant = traceDe($site);
    $agir();
    expect(traceDe($site))->not->toBe($avant);
})->with(['une rubrique acceptée avant', 'une formation acceptée avant', 'des horaires acceptés avant', 'un accord accepté avant', 'la réouverture d’une page retirée']);

test('une demande de représentation ou une invitation en attente ne bloque pas ce que l’école a demandé', function () {
    foreach (['une rubrique acceptée avant', 'une formation acceptée avant', 'des horaires acceptés avant', 'un accord accepté avant'] as $voie) {
        [$site, $agir] = voieDePublication($voie);
        RepresentationRequest::factory()->create(['campus_id' => $site->id]);
        SchoolInvitation::factory()->gestionnaire($site)->create();
        $avant = traceDe($site);
        $agir();
        expect(traceDe($site))->not->toBe($avant);
    }
});

test('cacher en urgence passe pendant un désaccord, de la demande jusqu’au retrait', function () {
    $fondateur = agentInterne('fondateur');
    $site = ecoleATraiter(['public_phone' => '242060000000', 'public_phone_agreed_on' => '2026-10-01']);
    desaccordSur($site);
    $item = app(ProposerRubrique::class)->retirerEnUrgence($fondateur, $site->id, 'telephone', '242060000000', 'Numéro réattribué', null);
    $this->get($site->adressePublique().'/')->assertOk()->assertDontSee('242060000000')->assertDontSeeText('06 000 00 00');

    $collegue = agentInterne('administrateur');
    $page = accueil($collegue, ['demande' => 'rubriques.'.$item->id]);
    expect(accueilLu(ouvrirEnInterne($collegue, route('admin')))['lignes'])->toContain('rubriques.'.$item->id);
    appuyer($collegue, $page, 'Accepter')->assertSessionHasNoErrors();
    $page = accueil($collegue, ['demande' => 'rubriques.'.$item->id]);
    $this->travel(5)->seconds();
    appuyer($collegue, $page, 'Publier')->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('diffusee')->and($site->fresh()->public_phone)->toBeNull();

    // Retirer la page entière, et ôter un accord en ligne, cachent aussi.
    app(ChangerPublication::class)->handle($fondateur, $site->id, $site->fresh()->page_version, 'La direction le demande', true);
    $accord = accordATraiter('diffuse');
    desaccordSur($accord->campus);
    app(AccordDePublication::class)->traiter($fondateur, $accord->id, 'retirer', 1, 'Numéro personnel');
    expect($accord->refresh()->status)->toBe('retire');
});

test('refuser, demander une précision et annuler restent possibles : rien ne paraît', function () {
    $agent = agentInterne('fondateur');
    foreach (['refuser' => 'refusee', 'preciser' => 'precision'] as $geste => $etat) {
        $rubrique = rubriqueATraiter('envoyee');
        $formation = formationATraiter('envoyee');
        $horaires = horairesATraiter('envoyee');
        array_map(desaccordSur(...), [$rubrique->campus, $formation->campus, $horaires->campus]);
        $champs = ['geste' => $geste, 'revision' => 1, 'message' => 'Quel est le bon jour ?'];
        app(SuivreRubrique::class)->agir($agent, $rubrique->campus_id, $rubrique->id, null, $champs);
        app(SuivreFormation::class)->agir($agent, $formation->campus_id, $formation->id, null, $champs);
        app(TraiterProposition::class)->handle($agent, $horaires->id, $geste, 1, $champs['message']);
        expect([$rubrique->refresh()->status, $formation->refresh()->status, $horaires->refresh()->status])->toBe([$etat, $etat, $etat]);
    }
    $accord = accordATraiter('soumis');
    desaccordSur($accord->campus);
    app(AccordDePublication::class)->traiter($agent, $accord->id, 'refuser', 1, 'Numéro personnel');
    $annulee = rubriqueATraiter('envoyee');
    desaccordSur($annulee->campus);
    app(SuivreRubrique::class)->agir(User::findOrFail($annulee->author_id), $annulee->campus_id, $annulee->id, $annulee->membership_id, ['geste' => 'annuler', 'revision' => 1]);
    expect($accord->refresh()->status)->toBe('refuse')->and($annulee->refresh()->status)->toBe('retiree');
});

/* ---- « À traiter » ---- */

dataset('demandes gardées', [
    'rubriques' => ['rubriques', 'envoyee', 'acceptee'], 'formations' => ['formations', 'envoyee', 'acceptee'],
    'horaires' => ['horaires', 'envoyee', 'acceptee'], 'accords' => ['accords', 'soumis', 'verifie'], 'première page' => ['premiere', 'preparee', 'preparee'],
]);

test('une demande gardée sort d’« À traiter », se lit dans « En attente » avec sa raison, et revient à sa date', function (string $source, string ...$etats) {
    $fondateur = agentInterne('fondateur');
    foreach (array_unique($etats) as $etat) {
        $this->travelTo('2026-12-10 10:00');
        [$cle, $item] = demandeDe($source, $etat);
        $this->travelTo('2026-12-12 10:00');
        [$apres] = demandeDe('rubriques', 'envoyee');
        $this->travelTo('2026-12-20 10:00');
        $lu = fn (): array => accueilLu(ouvrirEnInterne($fondateur, route('admin')));
        $avant = $lu();
        expect(array_slice($avant['lignes'], 0, 2))->toBe([$cle, $apres]);

        $cas = desaccordSur($item->campus);
        $page = accueil($fondateur);
        $pendant = $lu();
        // Le désaccord prend sa ligne ; la demande n'est plus comptée nulle part.
        expect($pendant['lignes'])->toBe([$apres, 'gouvernance.'.$cas->id])->and($pendant['nombres']['tout'])->toBe(2);
        $attente = $page->querySelector('[data-gardees]');
        expect($attente)->not->toBeNull()->and($attente->textContent)->toContain($item->campus->institution->name)->toContain(DESACCORD);
        expect(array_map(fn ($a) => $a->getAttribute('href'), iterator_to_array($attente->querySelectorAll('a'))))->toContain(route('admin.gouvernance.voir', $item->campus->institution_id));

        clore($cas);
        expect($lu())->toBe($avant)->and(accueil($fondateur)->querySelector('[data-gardees]'))->toBeNull();
        DB::table($item->getTable())->where('id', $item->id)->update(['status' => $source === 'accords' ? 'refuse' : 'retiree'] + ($source === 'accords' ? ['closed_at' => now(), 'closed_by' => $fondateur->id] : []));
        DB::table('campus_section_proposals')->where('id', explode('.', $apres)[1])->update(['status' => 'retiree']);
    }
})->with('demandes gardées');

test('la demande gardée s’ouvre encore : la raison à la place d’Accepter ou de Publier, et Refuser reste là', function (string $source, string ...$etats) {
    foreach (array_unique($etats) as $etat) {
        [$cle, $item] = demandeDe($source, $etat);
        desaccordSur($item->campus);
        foreach (['fondateur', 'decideur'] as $role) {
            $page = dossierOuvert($agent = agentInterne($role), $item->campus, ['demande' => $cle]);
            $texte = texteDe($page);
            if (! in_array($etat, ['acceptee', 'verifie'], true) || $role === 'fondateur') {
                expect(ouverte($page))->toBe($cle)->and($page->querySelector('[data-ouverte] [data-attend]')?->textContent)->toContain(DESACCORD)
                    ->and($texte)->not->toContain('Cette demande n’attend plus ta décision');
            }
            expect($texte)->not->toContain('litige');
            foreach ($page->querySelectorAll('main button, main a.bouton') as $bouton) {
                expect(trim($bouton->textContent))->not->toMatch('/^(Accepter|Publier|Relire la page|Relire et publier|Envoyer à l’école)$/u');
            }
            if ($etat === 'envoyee') {
                expect($texte)->toContain('Refuser')->toContain('Demander une précision');
            }
        }
        // Qui ne gère pas les accès lit qui doit s'en occuper, pas un lien qui lui répondrait non.
        expect($texte)->toContain('La personne qui gère les accès doit s’en occuper');
    }
})->with('demandes gardées');

/** Le dossier d'une école, tel que cette personne le lit. */
function dossierOuvert(User $agent, Campus $site, array $adresse = []): HTMLDocument
{
    return HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin.catalogue.site', [$site] + $adresse))->assertOk()->getContent(), LIBXML_NOERROR);
}

test('ce qui coince déjà en ligne et le retrait urgent restent dans « À traiter »', function () {
    $urgent = retraitUrgent();
    $echec = rubriqueATraiter('echec');
    $question = formationATraiter('recue');
    $precision = ecriteParNtanova('rubriques', 'precision');
    $cles = ['rubriques.'.$urgent->id, 'rubriques.'.$echec->id, 'formations.'.$question->id, 'rubriques.'.$precision->id];
    foreach ([$urgent, $echec, $question, $precision] as $item) {
        desaccordSur($item->campus);
    }
    expect(accueilLu(ouvrirEnInterne(agentInterne('fondateur'), route('admin')))['lignes'])->toContain(...$cles);
});

test('les écrans par sorte ne proposent plus d’accepter ni de publier pendant un désaccord', function (string $source, string $adresse) {
    $agent = agentInterne('fondateur');
    foreach (['envoyee' => 'soumis', 'acceptee' => 'verifie'] as $etat => $accord) {
        [, $item] = demandeDe($source, $source === 'accords' ? $accord : $etat);
        desaccordSur($item->campus);
    }
    $page = HTMLDocument::createFromString(ouvrirEnInterne($agent, route($adresse))->assertOk()->assertSeeText(DESACCORD)->getContent(), LIBXML_NOERROR);
    $boutons = array_map(fn ($b) => trim($b->textContent), iterator_to_array($page->querySelectorAll('main button')));
    expect(array_intersect($boutons, ['Accepter', 'Publier']))->toBe([]);
})->with([['rubriques', 'admin.rubriques.index'], ['formations', 'admin.formations.index'], ['horaires', 'admin.relecture'], ['horaires', 'admin.publication.index'], ['accords', 'admin.accords']]);

/* ---- Côté école, côté familles ---- */

test('l’école lit que sa demande est reçue, sans savoir qu’il y a un désaccord ni avec qui', function (string $source, string ...$etats) {
    foreach (array_unique($etats) as $etat) {
        [, $item] = demandeDe($source, $etat);
        $mandat = SchoolMembership::query()->findOrFail($item->membership_id);
        $page = fn () => $this->actingAs($mandat->user)->get(route('ecole.page.hub', $item->campus->public_number))->assertOk();
        $page()->assertDontSeeText(ATTEND_ECOLE);
        $cas = desaccordSur($item->campus);
        $lu = $page()->assertSeeText(ATTEND_ECOLE)->assertDontSeeText('bientôt en ligne');
        foreach (['désaccord', 'litige', 'Motif privé', User::findOrFail($cas->opened_by)->name] as $interdit) {
            $lu->assertDontSee($interdit);
        }
        clore($cas);
        $page()->assertDontSeeText(ATTEND_ECOLE);
    }
})->with(['rubriques' => ['rubriques', 'envoyee', 'acceptee', 'confirmee'], 'formations' => ['formations', 'envoyee', 'acceptee'], 'horaires' => ['horaires', 'envoyee', 'acceptee'], 'accords' => ['accords', 'soumis', 'verifie']]);

test('sans rien demander, l’école ne lit rien de plus ; elle peut encore envoyer une demande', function () {
    $site = ecoleATraiter();
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    desaccordSur($site);
    $this->actingAs($mandat->user)->get(route('ecole.page.hub', $site->public_number))->assertOk()->assertDontSeeText('NTanova vérifie d’abord');
    $item = app(ProposerRubrique::class)->enregistrer($mandat->user, $site->id, 'mot_direction', $mandat->id, ['statement_body' => 'Bienvenue.', 'statement_stated_on' => now('Africa/Brazzaville')->toDateString()]);
    expect($item->status)->toBe('envoyee');
    $this->get(route('ecole.page.hub', $site->public_number))->assertOk()->assertSeeText(ATTEND_ECOLE);
});

test('l’accueil de l’école et l’écran de confirmation disent la même chose, sans promettre une date', function () {
    $item = horairesATraiter('acceptee');
    $mandat = SchoolMembership::query()->findOrFail($item->membership_id);
    $accueil = fn () => $this->actingAs($mandat->user)->followingRedirects()->get(route('ecole.espace', $mandat))->assertOk();
    $accueil()->assertDontSeeText('NTanova vérifie d’abord');
    desaccordSur($item->campus);
    $accueil()->assertSeeText(ATTEND_ECOLE)->assertDontSeeText('désaccord');
    $this->get(route('horaires.fiche', [$mandat, $item->campus]))->assertOk()->assertSeeText(ATTEND_ECOLE)->assertDontSeeText('bientôt en ligne');
});

test('une page retirée ne propose pas de la reprendre pendant un désaccord : le dossier mène au désaccord', function () {
    $site = ecoleATraiter(['publication' => 'retiree', 'retired_at' => now()]);
    $agent = agentInterne('fondateur');
    expect(texteDe(dossierOuvert($agent, $site)))->toContain('Reprendre en brouillon');
    desaccordSur($site, 'un autre site');
    $page = dossierOuvert($agent, $site);
    expect(texteDe($page))->toContain(DESACCORD)->not->toContain('Reprendre en brouillon')
        ->and($page->querySelector('a[href^="'.route('admin.gouvernance.voir', $site->institution_id).'"]'))->not->toBeNull();
});

test('la page publique ne dit rien et ne change pas', function () {
    $item = rubriqueATraiter('acceptee');
    $lire = fn (): string => $this->get($item->campus->adressePublique().'/')->assertOk()->getContent();
    $avant = $lire();
    desaccordSur($item->campus);
    expect($pendant = $lire())->not->toContain('désaccord')->not->toContain('qui représente');
    $propre = fn (string $page): string => (string) preg_replace('/name="_token" value="[^"]*"|nonce="[^"]*"/', '', $page);
    expect($propre($pendant))->toBe($propre($avant));
});

test('ouvrir un désaccord sur un site attend la publication en cours sur un autre site de la même école', function () {
    $site = ecoleATraiter();
    $autre = Campus::factory()->publiee()->create(['institution_id' => $site->institution_id, 'public_number' => 748001, 'public_slug' => 'annexe', 'label' => 'Annexe']);
    DB::enableQueryLog();
    app(TraiterLitige::class)->ouvrir(agentInterne('fondateur'), $site->institution_id, $site->id, 'Deux directions');
    $verrous = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'from "campuses"') && str_contains($q['query'], 'for update'));
    DB::disableQueryLog();
    expect($verrous)->not->toBe([])->and(CampusSectionProposal::query()->count())->toBe(0)->and($autre->institution_id)->toBe($site->institution_id);
    // Un site d'une autre école ne se nomme pas ici.
    expect(fn () => app(TraiterLitige::class)->ouvrir(agentInterne('fondateur'), $site->institution_id, ecoleATraiter()->id, 'Deux directions'))->toThrow(NotFoundHttpException::class);
});

/* ---- Ce que les écrans disent avant et pendant ---- */

test('avant de retirer une page, le compte annoncé est celui des demandes réellement fermées', function () {
    $agent = agentInterne('fondateur');
    $ouvertes = fn (Campus $site): int => array_sum(array_map(fn (string $table): int => DB::table($table)->where('campus_id', $site->id)
        ->whereNotIn('status', ['refusee', 'annulee', 'remplacee', 'retiree', 'refuse', 'retire', 'remplace', 'diffusee', 'diffuse', 'constatee', 'constate', 'echec', 'publiee'])->count(),
        ['campus_section_proposals', 'program_proposals', 'page_proposals', 'publication_agreements', 'campus_publication_proposals']));
    $annonce = fn (Campus $site): ?string => dossierOuvert($agent, $site->fresh())->querySelector('[data-fermees]')?->getAttribute('data-fermees');

    $site = ecoleATraiter();
    expect($annonce($site))->toBeNull();
    foreach (['rubriques' => ['envoyee', 'diffusee'], 'formations' => ['acceptee', 'constatee'], 'horaires' => ['envoyee'], 'accords' => ['soumis']] as $source => $etats) {
        foreach ($etats as $etat) {
            [, $item] = demandeDe($source, $etat);
            $item->newQuery()->whereKey($item->id)->update(['campus_id' => $site->id] + (isset($item->getAttributes()['institution_id']) ? ['institution_id' => $site->institution_id] : []));
        }
    }
    desaccordSur($site);
    expect($avant = $ouvertes($site))->toBe(4)->and($annonce($site))->toBe((string) $avant)
        ->and(ouvrirEnInterne($agent, route('admin.publication.index'))->assertOk()->getContent())->toContain('data-fermees="'.$avant.'"')->toContain('Retirer la page')->not->toContain('Retirer la fiche');
    app(ChangerPublication::class)->handle($agent, $site->id, $site->fresh()->page_version, 'Retrait demandé', true);
    expect($ouvertes($site))->toBe(0);
});

test('partout où le désaccord se dit, il se règle en un lien, ou l’écran dit qui s’en occupe', function (string $source, string $adresse) {
    [, $item] = demandeDe($source, $source === 'accords' ? 'soumis' : 'envoyee');
    desaccordSur($item->campus);
    $lien = 'a[href^="'.route('admin.gouvernance.voir', $item->campus->institution_id).'"]';
    foreach (['fondateur' => true, 'decideur' => false] as $role => $regle) {
        $ouvrir = fn (string $url) => HTMLDocument::createFromString(ouvrirEnInterne(agentInterne($role), $url)->assertOk()->assertSeeText(DESACCORD)->getContent(), LIBXML_NOERROR);
        foreach ([$ouvrir(route($adresse)), $ouvrir(route('admin', ['demande' => $source.'.'.$item->id]))] as $page) {
            $demande = $page->querySelector('#demande-'.$item->id.' [data-attend]');
            expect($demande?->querySelector($lien) !== null)->toBe($regle)
                ->and(str_contains((string) $demande?->textContent, 'La personne qui gère les accès'))->toBe(! $regle);
        }
    }
})->with([['rubriques', 'admin.rubriques.index'], ['formations', 'admin.formations.index'], ['horaires', 'admin.relecture'], ['accords', 'admin.accords']]);

test('une liste d’écoles lit les désaccords une seule fois', function (string $source, string $adresse) {
    $agent = agentInterne('fondateur');
    foreach (range(1, 3) as $rang) {
        [, $item] = demandeDe($source, $source === 'accords' ? 'soumis' : 'envoyee');
        desaccordSur($item->campus);
    }
    DB::enableQueryLog();
    ouvrirEnInterne($agent, route($adresse))->assertOk();
    $lectures = array_filter(DB::getQueryLog(), fn (array $q): bool => str_starts_with($q['query'], 'select') && str_contains($q['query'], 'governance_cases'));
    DB::disableQueryLog();
    expect(count($lectures))->toBe(1);
})->with([['horaires', 'admin.relecture'], ['accords', 'admin.accords'], ['horaires', 'admin.publication.index']]);

test('avant d’ouvrir puis de clore un désaccord, la relecture dit ce qui attend et ce qui revient', function () {
    $agent = agentInterne('fondateur');
    $site = ecoleATraiter();
    $dire = function (string $route, array $parametres, array $champs) use ($agent): string {
        ouvrirEnInterne($agent, route('admin.gouvernance.voir', $parametres[0]))->assertOk();
        $this->travel(5)->seconds();

        return $this->followingRedirects()->post(route($route, $parametres), $champs)->assertOk()->getContent();
    };
    expect($dire('admin.gouvernance.ouvrir', [$site->institution_id], ['motif' => 'Deux personnes']))->toContain(DesaccordOuvert::A_L_OUVERTURE);
    $cas = desaccordSur($site);
    expect($dire('admin.gouvernance.clore', [$site->institution_id, $cas->id], ['motif' => 'Pièces relues']))->toContain(DesaccordOuvert::A_LA_CLOTURE);
    desaccordSur($site, 'un autre site');
    expect($dire('admin.gouvernance.clore', [$site->institution_id, $cas->id], ['motif' => 'Pièces relues']))->toContain(DesaccordOuvert::RESTE_EN_ATTENTE)->not->toContain(DesaccordOuvert::A_LA_CLOTURE);
    // Le second désaccord touche aussi ce poste : une seule puce le dit, la phrase dit ce qu'il gèle.
    expect(substr_count($page = $dire('admin.gouvernance.clore', [$site->institution_id, $cas->id], ['motif' => 'Pièces relues']), 'Un autre désaccord'))->toBe(1)
        ->and($page)->toContain('Les nominations y restent bloquées')->not->toContain('une direction pourra de nouveau y être nommée');
});

test('avant chaque envoi, l’école lit que sa demande attendra, sans le mot désaccord ; un retrait urgent n’en dit rien', function () {
    $site = ecoleATraiter();
    CampusCycle::factory()->for($site)->create();
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $page = fn (string $adresse): string => $this->actingAs($mandat->user)->followingRedirects()->get($adresse)->assertOk()->assertDontSeeText('désaccord')->getContent();
    $formulaires = [
        AdressesEcole::rubrique($site, 'localisation', $mandat), AdressesEcole::rubrique($site, 'photos', $mandat),
        AdressesEcole::formationsPreparer($site, 'creer', null, null, $mandat), route('horaires.fiche', [$mandat, $site]),
        AdressesEcole::accords($site, RubriquePublique::Telephone, $mandat), AdressesEcole::accords($site, RubriquePublique::Frais, $mandat),
    ];
    foreach ($formulaires as $adresse) {
        expect($page($adresse))->not->toContain('data-avant-envoi');
    }
    desaccordSur($site);
    foreach ($formulaires as $adresse) {
        expect(substr_count($page($adresse), DesaccordOuvert::AVANT_ENVOI))->toBe(1, $adresse);
    }
    // « Ma page » porte les retraits urgents : ils passent, rien n'y annonce une attente.
    expect($page(AdressesEcole::maPage($site, $mandat)))->not->toContain('data-avant-envoi');
    $site->forceFill(['public_phone' => '242060000000', 'public_phone_agreed_on' => '2026-10-01'])->save();
    app(ProposerRubrique::class)->retirerEnUrgence($mandat->user, $site->id, 'telephone', '242060000000', 'Numéro réattribué', $mandat->id);
    expect($page(AdressesEcole::maPage($site, $mandat)))->toContain('Les familles ne voient déjà plus ce que vous avez retiré')->not->toContain(DesaccordOuvert::VERIFIE);
});

test('après avoir donné un numéro ou des prix, l’école lit que sa demande attend, et non que sa page se met à jour', function (RubriquePublique $rubrique, array $champs) {
    foreach ([false, true] as $desaccord) {
        $site = ecoleATraiter(['publication_mode' => ModePublication::Relecture]);
        $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
        if ($desaccord) {
            desaccordSur($site);
        }
        $preuve = app(AccordDePublication::class)->preuve($site, $mandat, $rubrique);
        $this->actingAs($mandat->user)->post(AdressesEcole::accordsDonner($site, $rubrique, $mandat), $champs + ['accord' => '1', 'preuve' => $preuve])->assertSessionHasNoErrors()
            ->assertSessionHas('status', $desaccord ? ATTEND_ECOLE : 'C’est envoyé. NTanova vérifie, puis met votre page à jour.');
    }
})->with([
    'numéro' => [RubriquePublique::Telephone, ['numero' => '06 000 00 00']],
    'prix' => [RubriquePublique::Frais, ['tarifs' => [['cycle' => 'primaire', 'classe' => 'CM2', 'annee' => '2026-2027', 'mode' => 'exact', 'montant' => '15000', 'periode' => 'mois']]]],
]);

test('avant d’envoyer des prix, premiers ou nouveaux, l’école ne lit plus qu’ils vont paraître', function (bool $enLigne, string $promesse, string $attente) {
    $site = ecoleATraiter(['publication_mode' => ModePublication::Relecture]);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $tarif = ['cycle' => 'primaire', 'classe' => 'CM2', 'annee' => '2026-2027', 'mode' => 'exact', 'montant' => 15000, 'periode' => 'mois'];
    $accord = $enLigne ? accordATraiter('constate', ['campus_id' => $site->id, 'membership_id' => $mandat->id, 'author_id' => $mandat->user_id, 'verified_by' => $agent = User::factory()->create()->id, 'verified_at' => now(),
        'published_by' => $agent, 'published_at' => now(), 'section' => RubriquePublique::Frais, 'payload' => ['tarifs' => [$tarif]]]) : null;
    app(BrouillonDeFrais::class)->garder($site, [['montant' => 16000] + $tarif], app(BrouillonDeFrais::class)->base($site, $accord));
    $envoi = fn (): string => $this->actingAs($mandat->user)->get(AdressesEcole::accords($site, RubriquePublique::Frais, $mandat))->assertOk()->assertSeeText('Envoyer ces prix')->getContent();
    expect($envoi())->toContain($promesse)->not->toContain('data-avant-envoi');
    desaccordSur($site);
    expect($envoi())->not->toContain($promesse)->not->toContain('désaccord')->toContain($attente)->toContain('data-avant-envoi');
})->with([
    'premiers prix' => [false, 'puis ces prix paraissent sur votre page', 'Ces prix attendront : votre page ne change pas pour le moment.'],
    'nouveaux prix' => [true, 'Cette liste remplacera tous les prix de votre page, après vérification.', 'Cette liste attendra : votre page ne change pas pour le moment. Ensuite, elle remplacera tous vos prix en ligne.'],
]);

test('« Corriger la page » dit la raison, même quand l’école a un compte, et ne promet plus de relire ni de publier', function (string $source, string $etat) {
    [, $item] = demandeDe($source, $etat);
    $agent = agentInterne('fondateur');
    $site = $item->campus;
    $lire = fn () => HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin.rubriques.ma-page', $site))->assertOk()->getContent(), LIBXML_NOERROR);
    $etats = fn (HTMLDocument $page): array => array_map(fn ($e) => trim($e->textContent), iterator_to_array($page->querySelectorAll('#suivi .pastille-etat')));
    $avant = $etats($lire());
    expect(array_intersect($avant, ['À relire', 'À publier']))->not->toBe([]);
    desaccordSur($site);
    $page = $lire();
    expect(array_intersect($etats($page), ['À relire', 'À publier']))->toBe([])->and($etats($page))->toContain('En attente')
        ->and($page->querySelector('main a[href^="'.route('admin.gouvernance.voir', $site->institution_id).'"]'))->not->toBeNull();
})->with([['rubriques', 'envoyee'], ['formations', 'acceptee'], ['horaires', 'envoyee'], ['accords', 'soumis']]);

test('le dossier ne conseille plus de faire confirmer la page pendant un désaccord', function () {
    $site = ecoleATraiter();
    SchoolMembership::factory()->directeurDuSite($site)->create();
    $agent = agentInterne('fondateur');
    $conseil = 'demande à la direction de confirmer sa page';
    expect(texteDe(dossierOuvert($agent, $site)))->toContain($conseil);
    desaccordSur($site);
    $page = dossierOuvert($agent, $site);
    $lien = $page->querySelector('#niveau a[href^="'.route('admin.gouvernance.voir', $site->institution_id).'"]');
    expect(texteDe($page))->not->toContain($conseil)->and($lien)->not->toBeNull();
    // Ouvert depuis le dossier, le désaccord y ramène.
    $gouvernance = HTMLDocument::createFromString(ouvrirEnInterne($agent, $lien->getAttribute('href'))->assertOk()->getContent(), LIBXML_NOERROR);
    expect($gouvernance->querySelector('.retour-a-traiter a')->getAttribute('href'))->toStartWith(route('admin.catalogue.site', $site));
});

test('un accord noté n’est « chez l’école » que si elle a un compte pour le confirmer', function () {
    foreach ([[false, 'Accord noté, en attente', false], [true, 'Changement chez l’école', true]] as [$compte, $mot, $chezElle]) {
        $item = accordNoteATraiter($compte);
        $rubriques = app(RubriquesDuDossier::class);
        expect($rubriques->attentes($item->campus))->toBe([$item->section->value => $mot])
            ->and($rubriques->chezEcole($item->campus))->toBe([$item->section->value => $chezElle]);
    }
});
