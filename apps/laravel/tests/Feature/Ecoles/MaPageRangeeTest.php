<?php

use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setTime(10, 0));
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_number' => 700610, 'public_slug' => 'rive', 'label' => 'Rive', 'city' => 'Brazzaville', 'landmark' => 'Portail vert',
        'signboard_phone' => null, 'public_phone' => null, 'shifts' => []]);
    $this->site->institution->update(['name' => 'École fictive du Fleuve']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->page = SchoolMembership::factory()->gestionnaire($this->site)->create();
    $this->lire = fn (SchoolMembership $qui, string $adresse): Element => HTMLDocument::createFromString($this->actingAs($qui->user)->get($adresse)->assertOk()->getContent(), LIBXML_NOERROR)->documentElement;
    $this->maPage = fn (SchoolMembership $qui): Element => ($this->lire)($qui, route('ecole.page.hub', $this->site->public_number));
    $this->texte = fn (?Element $element): string => trim(preg_replace('/\s+/u', ' ', (string) $element?->textContent));
    $this->envoyer = function (string $rubrique, array $champs): CampusSectionProposal {
        $this->actingAs($this->direction->user)->post(route('ecole.page.rubrique.enregistrer', [$this->site->public_number, CampusSectionProposal::slugPour($rubrique)]), $champs)->assertSessionHasNoErrors();

        return CampusSectionProposal::query()->where('section', $rubrique)->latest('created_at')->latest('id')->firstOrFail();
    };
    $this->equiper = fn (string $cle): CampusSectionProposal => ($this->envoyer)('equipements', ['observed_on' => ContenuRubrique::jour(), 'equipements' => [$cle => ['value' => 'present', 'note' => 'Note '.$cle]]]);
    $this->refuser = function (CampusSectionProposal $item, string $motif): void {
        $agent = agentInterne('decideur');
        $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
            ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'refuser', 'revision' => $item->revision, 'message' => $motif])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
    };
});

test('chaque rubrique dit ce que lisent les familles, sa date et son état ; vide, elle dit à quoi elle sert', function () {
    $this->site->forceFill(['statement_body' => 'Bienvenue au bord du fleuve.', 'statement_stated_on' => '2026-12-10'])->save();
    $page = ($this->maPage)($this->direction);
    $titres = array_map($this->texte, iterator_to_array($page->querySelectorAll('.pp-workspace h2[data-groupe]')));
    expect($titres)->toBe(['Identité et lieu', 'Offre et pédagogie', 'Inscriptions et contacts', 'Confiance et vie de l’école'])
        ->and(($this->texte)($page->querySelector('[data-rubrique=mot_direction]')))->toContain('Mot de la direction', '« Bienvenue au bord du fleuve. »', '10 décembre 2026', 'En ligne')
        ->and(($this->texte)($page->querySelector('.pp-completude')))->toContain('Votre page est à jour');
    foreach ($page->querySelectorAll('[data-rubrique]') as $ligne) {
        $vide = $ligne->hasAttribute('data-vide');
        expect(($this->texte)($ligne->querySelector('.pastille-etat')))->toBe($vide ? 'À ajouter' : 'En ligne')
            ->and(mb_strlen(($this->texte)($ligne->querySelector('.pp-carte-valeur, .pp-carte-vide-texte'))))->toBeGreaterThan($vide ? 25 : 3);
    }
    expect(($this->texte)($page->querySelector('main')))->not->toContain('incomplet', 'À compléter');
});

test('un changement qui attend NTanova se distingue de ce que lisent les familles, sans délai promis', function () {
    ($this->envoyer)('localisation', ['city' => 'Brazzaville', 'landmark' => 'Face au marché']);
    $page = ($this->maPage)($this->direction);
    expect(($this->texte)($page->querySelector('.etat-page')))->toContain('1 changement attend NTanova', 'Les familles lisent encore')
        ->and(($this->texte)($page->querySelector('[data-rubrique=localisation]')))->toContain('Portail vert', 'Envoyée à NTanova')->not->toContain('Face au marché')
        ->and(($this->texte)($page->querySelector('.demandes-page')))->toContain('Vos demandes (1)', 'Face au marché', 'Envoyée à NTanova le ');

    CampusSectionProposal::query()->update(['status' => 'diffusee', 'published_at' => now(), 'published_by' => agentInterne()->id, 'decided_by' => agentInterne()->id, 'decided_at' => now()]);
    expect(($this->texte)(($this->maPage)($this->direction)->querySelector('main')))->toContain('Publié, votre page se met à jour')->not->toContain('vérification à', 'contrôle à');
});

test('deux équipements refusés se lisent tous les deux, et répondre à l’un laisse l’autre', function () {
    ($this->refuser)(($this->equiper)('eau'), 'Précisez la source de l’eau.');
    ($this->refuser)(($this->equiper)('cloture'), 'La clôture n’est pas visible.');
    $demandes = fn (): string => ($this->texte)(($this->maPage)($this->direction)->querySelector('.demandes-page'));
    expect($demandes())->toContain('Vos demandes (2)', 'Précisez la source de l’eau.', 'La clôture n’est pas visible.')
        ->and(($this->texte)(($this->maPage)($this->direction)->querySelector('[data-rubrique=equipements]')))->toContain('2 demandes refusées');

    ($this->equiper)('eau');
    expect($demandes())->toContain('La clôture n’est pas visible.')->not->toContain('Précisez la source de l’eau.');
});

test('« Revoir ma demande » rouvre le formulaire avec ce qui a été refusé, et sa raison', function () {
    $mot = ($this->envoyer)('mot_direction', ['statement_body' => 'Un mot trop long à relire.', 'statement_stated_on' => ContenuRubrique::jour()]);
    ($this->refuser)($mot, 'Retirez le nom de l’élève.');
    $lien = ($this->maPage)($this->direction)->querySelector('.demandes-page a.revoir');
    $ecran = ($this->lire)($this->direction, $lien->getAttribute('href'));
    expect(($this->texte)($lien))->toBe('Revoir ma demande')->and($ecran->querySelector('#mot-corps')->textContent)->toBe('Un mot trop long à relire.')
        ->and(($this->texte)($ecran->querySelector('.reprise')))->toContain('Retirez le nom de l’élève.');
    // La demande d'une autre rubrique, ou encore en cours, ne remplit rien.
    expect(($this->lire)($this->direction, route('ecole.page.rubrique', [$this->site->public_number, 'localisation-et-repere', 'reprendre' => $mot->id]))->querySelector('.reprise'))->toBeNull();
    $accord = PublicationAgreement::factory()->create(['campus_id' => $this->site->id, 'membership_id' => $this->direction->id, 'section' => 'telephone', 'payload' => ['numero' => '+242060000044']]);
    $accord->clore(agentInterne(), 'refuse', 'Ce numéro ne répond pas.');
    $revoir = array_values(array_filter(iterator_to_array(($this->maPage)($this->direction)->querySelectorAll('.demandes-page a.revoir')), fn (Element $a): bool => str_contains($a->getAttribute('href'), 'telephone')));
    expect(($this->lire)($this->direction, $revoir[0]->getAttribute('href'))->querySelector('[name=numero]')->getAttribute('value'))->toBe('+242 06 000 00 44');
    // L'historique garde la raison à côté du refus. Celle d'un numéro suit le droit qui ouvre ce numéro.
    $historique = route('ecole.page.historique', $this->site->public_number);
    expect(($this->texte)(($this->lire)($this->direction, $historique)))->toContain('Refusée Motif du refus : Retirez le nom de l’élève.', 'Motif du refus : Ce numéro ne répond pas.')
        ->and(($this->texte)(($this->lire)($this->page, $historique)))->toContain('Retirez le nom de l’élève.')->not->toContain('Ce numéro ne répond pas.');
});

test('la personne qui tient la page lit tout, n’ouvre que ce qui lui est permis, et sait qui peut le reste', function () {
    Campus::factory()->publiee()->create(['institution_id' => $this->site->institution_id, 'public_number' => 700611, 'public_slug' => 'colline', 'label' => 'Colline']);
    $page = ($this->maPage)($this->page);
    foreach (['telephone' => null, 'frais' => null, 'mot_direction' => '#qui-ecrit'] as $cle => $explication) {
        $ligne = $page->querySelector("[data-rubrique={$cle}]");
        // Pour le mot, la ligne mène à l'écran qui dit qui peut l'écrire ; jamais à un formulaire.
        expect(strstr((string) $ligne->querySelector('a')?->getAttribute('href'), '#') ?: null)->toBe($explication)->and(($this->texte)($ligne))->toContain('direction');
    }
    expect($page->querySelector('[data-rubrique=localisation] a'))->not->toBeNull();

    // Même par l'adresse, le formulaire qui finirait en refus ne se montre pas ; le serveur refuse toujours.
    $adresse = route('ecole.page.rubrique', [$this->site->public_number, 'mot-de-la-direction']);
    $ecran = ($this->lire)($this->page, $adresse);
    expect($ecran->querySelector('#mot-corps'))->toBeNull()->and(($this->texte)($ecran->querySelector('main')))->toContain('la direction de toute l’école');
    $this->post($adresse.'/enregistrer', ['statement_body' => 'Bonjour.', 'statement_stated_on' => ContenuRubrique::jour()])->assertForbidden();
});

test('avec plusieurs lieux, « Ma page » demande lequel, puis le nomme et mène aux autres', function () {
    $autre = Campus::factory()->publiee()->create(['institution_id' => $this->site->institution_id, 'public_number' => 700611, 'public_slug' => 'colline', 'label' => 'Colline']);
    $toute = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->create();
    $onglet = fn (string $adresse): string => array_values(array_filter(iterator_to_array(($this->lire)($toute, $adresse)->querySelectorAll('.menu-local a')), fn (Element $a): bool => ($this->texte)($a) === 'Page publique'))[0]->getAttribute('href');
    $choix = $onglet(route('ecole.page.espace', 700610));
    $lieux = ($this->lire)($toute, $choix);
    expect($choix)->toEndWith('/lieux')->and(($this->texte)($lieux->querySelector('main')))->toContain('Rive', 'Colline')
        ->and($lieux->querySelectorAll('main .lignes-courtes a')->length)->toBe(2);

    // Sur la page d'un lieu, l'onglet y reste ; les autres se choisissent en haut.
    $page = ($this->lire)($toute, route('ecole.page.hub', 700611));
    expect(($this->texte)($page->querySelector('.lieux-freres [aria-current]')))->toBe('Colline')
        ->and($page->querySelector('.lieux-freres a')->getAttribute('href'))->toBe(route('ecole.page.hub', 700610))
        ->and($onglet(route('ecole.page.rubrique', [700611, 'equipements'])))->toBe(route('ecole.page.hub', 700611));
    // Un seul lieu : aucune question.
    expect(($this->lire)($this->direction, route('ecole.page.hub', 700610))->querySelector('.lieux-freres'))->toBeNull();
    $this->actingAs($this->direction->user)->get(route('ecole.page.lieux', 700610))->assertRedirect(route('ecole.page.hub', 700610));
});

test('l’aperçu et la page publique ont le même contenu et la même feuille de style', function () {
    $this->site->forceFill(['shifts' => ['matin'], 'shifts_source' => 'ecole', 'shifts_declared_on' => '2026-12-20'])->save();
    CampusProgram::factory()->for($this->site)->create(['title' => 'Anglais', 'public_code' => 'anglais', 'cycle' => 'primaire']);
    CampusMedia::factory()->for($this->site)->create(['kind' => 'cover', 'width' => 1200, 'height' => 500]);
    CampusMedia::factory()->for($this->site)->create(['kind' => 'gallery', 'width' => 440, 'height' => 330]);
    $publique = HTMLDocument::createFromString($this->get($this->site->adressePublique().'/')->assertOk()->getContent(), LIBXML_NOERROR)->documentElement;
    $apercu = ($this->lire)($this->direction, route('ecole.page.apercu', 700610));
    $feuilles = fn (Element $page): array => array_map(fn (Element $lien): string => $lien->getAttribute('href'), iterator_to_array($page->querySelectorAll('link[rel=stylesheet]')));
    expect(($this->texte)($apercu->querySelector('article.fiche')))->toBe(($this->texte)($publique->querySelector('article.fiche')))
        ->and($feuilles($apercu))->toBe($feuilles($publique))
        ->and(array_map(fn (Element $e): string => $e->tagName.'.'.$e->className, iterator_to_array($apercu->querySelectorAll('article.fiche *'))))
        ->toBe(array_map(fn (Element $e): string => $e->tagName.'.'.$e->className, iterator_to_array($publique->querySelectorAll('article.fiche *'))));
    // Une photo ne s'étire pas au-delà de ses pixels.
    expect($publique->querySelector('.galerie img')->getAttribute('style'))->toContain('440px')
        ->and($apercu->querySelector('meta[name=robots]')->getAttribute('content'))->toBe('noindex')
        ->and($apercu->querySelector('.bandeau-apercu a')->getAttribute('href'))->toBe(route('ecole.page.hub', 700610));
});

test('« Répondre à NTanova » ouvre la réponse, le rappel de la demande dessous', function () {
    $item = ($this->envoyer)('localisation', ['city' => 'Brazzaville', 'landmark' => 'Face au marché']);
    $agent = agentInterne('decideur');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
        ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'preciser', 'revision' => 1, 'message' => 'Quel marché ?'])->assertSessionHasNoErrors();
    $accueil = ($this->lire)($this->direction, route('ecole.page.espace', 700610));
    $adresse = $accueil->querySelector('.geste-premier .action')->getAttribute('href');
    expect($adresse)->toEndWith('#demande-'.$item->id);
    $demande = ($this->lire)($this->direction, $adresse)->querySelector('#demande-'.$item->id);
    $lu = ($this->texte)($demande);
    expect(mb_strpos($lu, 'Quel marché ?'))->toBeLessThan(mb_strpos($lu, 'Réponse à NTanova'))
        ->and(mb_strpos($lu, 'Réponse à NTanova'))->toBeLessThan(mb_strpos($lu, 'Face au marché'));
    $page = ($this->maPage)($this->direction);
    expect(($this->texte)($page->querySelector('[data-rubrique=localisation]')))->toContain('NTanova attend votre réponse');
});

test('le retrait urgent se trouve sans crier, et le numéro est prêt quand on vient du numéro', function () {
    $this->site->forceFill(['public_phone' => '242060000044', 'public_phone_agreed_on' => '2026-12-01'])->save();
    CampusMedia::factory()->for($this->site)->create(['kind' => 'cover']);
    $page = ($this->maPage)($this->direction);
    $blocs = iterator_to_array($page->querySelectorAll('.retrait-urgent details'));
    expect($blocs)->toHaveCount(2)->and(($this->texte)($blocs[0]))->toContain('Retirer le numéro')->and($blocs[0]->hasAttribute('open'))->toBeFalse()
        ->and($page->querySelector('a[href="#titre-retrait-urgent"]'))->not->toBeNull();

    $lien = ($this->lire)($this->direction, route('ecole.page.accords.index', [700610, 'telephone']))->querySelector('a[href*="retrait"]')->getAttribute('href');
    $blocs = iterator_to_array(($this->lire)($this->direction, $lien)->querySelectorAll('.retrait-urgent details'));
    expect($blocs[0]->hasAttribute('open'))->toBeTrue()->and($blocs[1]->hasAttribute('open'))->toBeFalse();
    // Une raison oubliée rouvre le même formulaire.
    $this->from(route('ecole.page.hub', 700610))->post(route('ecole.page.retrait-urgent', 700610), ['rubrique' => 'photos', 'cible' => 'x', 'motif' => ''])->assertSessionHasErrors('motif');
    $blocs = iterator_to_array(($this->maPage)($this->direction)->querySelectorAll('.retrait-urgent details'));
    expect($blocs[1]->hasAttribute('open'))->toBeTrue();
});

test('l’accueil reste court : par lieu, un état et deux liens ; ce qui attend NTanova se dit avec un lien', function () {
    $accueil = ($this->lire)($this->direction, route('ecole.page.espace', 700610));
    foreach ($accueil->querySelectorAll('.lieu-ecole') as $lieu) {
        expect($lieu->querySelectorAll('a')->length)->toBeLessThanOrEqual(2);
    }
    expect(($this->texte)($accueil->querySelector('main')))->not->toContain('Questions reçues', 'Mon équipe', 'Adapter les fonctions', 'Aperçu famille');

    ($this->envoyer)('localisation', ['city' => 'Brazzaville', 'landmark' => 'Face au marché']);
    $premier = ($this->lire)($this->direction, route('ecole.page.espace', 700610))->querySelector('.geste-premier');
    expect(($this->texte)($premier))->toContain('Rien n’attend votre réponse', '1 changement attend NTanova')->not->toContain('Tout est à jour')
        ->and($premier->querySelector('a[href$="#suivi"]'))->not->toBeNull();
});

test('le nom, les classes et les photos disent leur date quand elle existe, et rien sinon', function () {
    CampusMedia::factory()->for($this->site)->create(['institution_id' => null, 'kind' => 'cover', 'taken_at' => '2026-11-04']);
    $lignes = fn (): array => array_map(fn (string $cle): string => ($this->texte)(($this->maPage)($this->direction)->querySelector("[data-rubrique=$cle]")), ['identite', 'enseignement', 'photos']);
    $this->site->forceFill(['surveyed_at' => null, 'profile_declared_on' => null, 'shifts_declared_on' => null, 'languages_declared_on' => null])->save();
    [$nom, $classes, $photos] = $lignes();
    expect($nom.$classes)->not->toContain('2026')->and($photos)->toContain('Prise le 4 novembre 2026');

    $this->site->forceFill(['surveyed_at' => '2026-11-20 09:00:00'])->save();
    [$nom, $classes] = $lignes();
    expect($nom)->toContain('Vu sur place le 20 novembre 2026')->and($classes)->toContain('Vu sur place le 20 novembre 2026');
});

test('« Autre formation » ne se lit pas à la place des horaires', function () {
    $this->site->cycles()->update(['cycle' => 'autre_formation']);
    $ligne = ($this->maPage)($this->direction)->querySelector('[data-rubrique=enseignement]');
    expect(($this->texte)($ligne))->not->toContain('Autre formation')->toContain('À ajouter');
});

test('ce qui est publié se distingue de ce qui attend, par le mot, le signe et la couleur', function () {
    $item = ($this->envoyer)('localisation', ['city' => 'Brazzaville', 'landmark' => 'Face au marché']);
    $signe = function (): array {
        $etat = ($this->maPage)($this->direction)->querySelector('.demandes-page .pastille-etat');

        return [str_contains($etat->className, 'pastille-publie'), $etat->querySelector('svg')?->innerHTML];
    };
    [$enLigne, $attente] = $signe();
    expect($enLigne)->toBeFalse()->and($attente)->not->toBeNull();
    $agent = agentInterne();
    $item->forceFill(['status' => 'diffusee', 'published_at' => now(), 'published_by' => $agent->id, 'decided_by' => $agent->id, 'decided_at' => now()])->save();
    [$enLigne, $publie] = $signe();
    expect($enLigne)->toBeTrue()->and($publie)->not->toBeNull()->not->toBe($attente);
    // Toujours pas visible après un essai : ce n'est plus « publié ».
    $item->forceFill(['check_attempts' => 1])->save();
    expect($signe()[0])->toBeFalse();
});

test('« demande » s’écrit et s’accorde, et un numéro se lit comme sur la page', function () {
    foreach (['localisation' => ['city' => 'Brazzaville', 'landmark' => 'Face au marché'], 'mot_direction' => ['statement_body' => 'Bonjour.', 'statement_stated_on' => ContenuRubrique::jour()]] as $rubrique => $champs) {
        ($this->envoyer)($rubrique, $champs)->forceFill(['status' => 'precision', 'dialogue' => [['geste' => 'preciser', 'texte' => 'Où ?']]])->save();
    }
    $titre = fn (): string => ($this->texte)(($this->maPage)($this->direction)->querySelector('.etat-page h2'));
    expect($titre())->toBe('2 demandes attendent votre réponse');
    CampusSectionProposal::query()->where('section', 'localisation')->delete();
    expect($titre())->toBe('1 demande attend votre réponse');

    $this->site->forceFill(['public_phone' => '242060000044', 'public_phone_agreed_on' => '2026-12-01'])->save();
    $page = ($this->maPage)($this->direction);
    // Safari transforme un numéro en lien : il coupait la phrase et perdait son espace.
    expect(($this->texte)($page->querySelector('#retrait-numero summary')))->toBe('Retirer le numéro +242 06 000 00 44')
        ->and($page->querySelector('meta[name=format-detection]')?->getAttribute('content'))->toBe('telephone=no');
    $this->actingAs($this->direction->user)->post(route('ecole.page.retrait-urgent', $this->site->public_number), ['rubrique' => 'telephone', 'cible' => '242060000044', 'motif' => 'Numéro réattribué'])->assertSessionHasNoErrors();
    // Ce qui est déjà masqué n'attend plus pour les familles.
    CampusSectionProposal::query()->where('urgent', false)->delete();
    expect(($this->texte)(($this->maPage)($this->direction)->querySelector('.etat-page')))->toContain('NTanova vérifie votre retrait urgent', 'ne voient déjà plus')->not->toContain('lisent encore');
    ($this->equiper)('eau');
    expect($titre())->toBe('1 changement attend NTanova');
    expect(($this->texte)(($this->maPage)($this->direction)->querySelector('main')))->toContain('Retirer le numéro +242 06 000 00 44')->not->toContain('242060000044', '[URGENT]');
});

test('le mot de la direction dit qui l’écrit et comment faire quand la personne ne le peut pas', function () {
    $adresse = route('ecole.page.rubrique', [$this->site->public_number, 'mot-de-la-direction']);
    $lire = fn (): string => ($this->texte)(($this->lire)($this->page, $adresse)->querySelector('#qui-ecrit'));
    // La direction de ce lieu existe, mais l'école a deux lieux : personne ne dirige l'ensemble.
    $autre = Campus::factory()->for($this->site->institution)->publiee()->create();
    expect($lire())->toContain('Seule la direction de toute l’école peut l’écrire', 'Personne ne représente encore toute l’école ici', 'Écrire à NTanova');
    $ligne = fn (): string => ($this->texte)(($this->maPage)($this->page)->querySelector('[data-rubrique=mot_direction]'));
    expect($ligne())->toContain('personne ne la représente encore ici')->not->toContain('qui s’en occupe');
    SchoolMembership::factory()->directeurEtablissement($this->site->institution)->create();
    expect($lire())->toContain('Donnez-lui votre texte', '« Page publique »')->not->toContain('Personne ne représente');
    expect($ligne())->toContain('C’est la direction de toute l’école qui s’en occupe.');
    $autre->delete();
    SchoolMembership::query()->whereNull('campus_id')->delete();
    expect($lire())->toContain('Seule la direction peut l’écrire', 'Donnez-lui votre texte');
});

test('retirer une photo en urgence montre chaque photo, et redit laquelle part', function () {
    $photos = collect([['cover', null], ['gallery', 'La cour'], ['gallery', null]])->map(fn (array $photo): CampusMedia => CampusMedia::factory()->for($this->site)
        ->create(['kind' => $photo[0], 'subject' => null, 'caption' => $photo[1], 'taken_at' => $photo[1] ? '2026-12-03 09:00:00' : null]));
    $page = ($this->maPage)($this->direction);
    $choix = iterator_to_array($page->querySelectorAll('#retrait-photo .choix-photo'));
    expect($choix)->toHaveCount(3);
    foreach ($choix as $carte) {
        $media = $photos->firstWhere('id', $carte->querySelector('input[type=radio][name=cible]')->getAttribute('value'));
        expect($carte->querySelector('img')->getAttribute('src'))->toContain($media->public_code);
    }
    $noms = array_map(fn (Element $carte): string => ($this->texte)($carte->querySelector('.nom-photo')), $choix);
    expect(array_unique($noms))->toHaveCount(3)->and(implode(' ', $noms))->toContain('Photo de couverture', 'Photo de galerie 1', 'La cour', 'Prise le 3 décembre 2026', 'Photo de galerie 2')
        // Rien n'est choisi d'avance : la première photo ne part pas par défaut.
        ->and($page->querySelector('#retrait-photo input[type=radio][checked]'))->toBeNull()
        ->and($page->querySelector('#retrait-photo [data-photo-choisie]'))->not->toBeNull();

    // Une raison oubliée garde la photo choisie, et la redit.
    $derniere = $photos->last();
    $this->from(route('ecole.page.hub', 700610))->post(route('ecole.page.retrait-urgent', 700610), ['rubrique' => 'photos', 'cible' => $derniere->id, 'motif' => '']);
    $page = ($this->maPage)($this->direction);
    expect($page->querySelector('#retrait-photo input[type=radio][checked]')->getAttribute('value'))->toBe($derniere->id)
        // Le rappel vient du script : sans lui, il se tait plutôt que de montrer une autre photo.
        ->and($page->querySelector('#retrait-photo [data-photo-choisie]')->hasAttribute('hidden'))->toBeTrue();
});

test('NTanova voit la photo même dont l’école demande le retrait, déjà cachée aux familles', function () {
    Storage::fake('local');
    [$visage, $cour] = array_map(function (string $nom): CampusMedia {
        $image = imagecreatetruecolor(40, 30);
        imagefill($image, 0, 0, crc32($nom) & 0xFFFFFF);
        ob_start();
        imagewebp($image);
        $octets = (string) ob_get_clean();
        Storage::disk('local')->put("media/{$nom}.webp", $octets);

        return CampusMedia::factory()->for($this->site)->create(['kind' => 'gallery', 'caption' => null, 'storage_path' => "media/{$nom}.webp", 'thumb_path' => null, 'sha256' => hash('sha256', $octets), 'thumb_sha256' => null]);
    }, ['visage', 'cour']);
    $this->actingAs($this->direction->user)->post(route('ecole.page.retrait-urgent', 700610), ['rubrique' => 'photos', 'cible' => $visage->id, 'motif' => 'Un visage'])->assertSessionHasNoErrors();
    $publique = fn (CampusMedia $photo): string => route('annuaire.media', [700610, $photo->public_code, 'apercu']);
    $this->get($publique($visage))->assertNotFound();
    $this->get($publique($cour))->assertOk();

    $images = HTMLDocument::createFromString(ouvrirEnInterne(agentInterne('decideur'), route('admin.rubriques.index'))->getContent(), LIBXML_NOERROR)->querySelectorAll('.comparaison img');
    expect($images->length)->toBe(1)
        ->and(hash('sha256', $this->get($images[0]->getAttribute('src'))->assertOk()->streamedContent()))->toBe($visage->sha256);
});

test('un retrait urgent sans photo choisie le dit et ne cache rien', function () {
    CampusMedia::factory()->for($this->site)->create(['kind' => 'cover']);
    $this->actingAs($this->direction->user)->from(route('ecole.page.hub', 700610))->post(route('ecole.page.retrait-urgent', 700610), ['rubrique' => 'photos', 'motif' => 'Un visage']);
    $bloc = ($this->maPage)($this->direction)->querySelector('#retrait-photo');
    expect($bloc->hasAttribute('open'))->toBeTrue()->and(($this->texte)($bloc))->toContain('Choisissez la photo à retirer.')->and($bloc->querySelector('textarea')->textContent)->toBe('Un visage')
        ->and(CampusSectionProposal::query()->count())->toBe(0);
});

test('qui ne peut pas écrire le mot de la direction trouve depuis « Ma page » qui le peut', function () {
    $ligne = ($this->maPage)($this->page)->querySelector('[data-rubrique=mot_direction]');
    $lien = $ligne->querySelector('a')?->getAttribute('href');
    expect(($this->texte)($ligne))->toContain('la direction')->and($lien)->toEndWith('#qui-ecrit');
    $ecran = ($this->lire)($this->page, $lien);
    expect(($this->texte)($ecran->querySelector('#qui-ecrit')))->toContain('Qui peut écrire ce mot ?')->and($ecran->querySelector('textarea[name=statement_body]'))->toBeNull();
});

test('un numéro se lit partout comme sur la page publique, jamais en chiffres collés', function () {
    $this->site->forceFill(['public_phone' => '242060000044', 'public_phone_agreed_on' => '2026-12-01', 'signboard_phone' => '242060000055'])->save();
    CampusMedia::factory()->for($this->site)->create(['kind' => 'cover']);
    $accord = fn (string $numero, string $etat, int $edition): PublicationAgreement => PublicationAgreement::factory()->for($this->site)->create(['membership_id' => $this->direction->id, 'membership_revision' => $this->direction->revision,
        'author_id' => $this->direction->user_id, 'section' => 'telephone', 'edition' => $edition, 'status' => $etat, 'payload' => ['numero' => $numero]]);
    $lireTout = function (): void {
        foreach (['ecole.page.hub', 'ecole.page.espace', 'ecole.page.apercu', 'ecole.page.historique', 'ecole.page.confirmer', 'ecole.page.plus', 'ecole.page.accords.index'] as $route) {
            $page = ($this->lire)($this->direction, route($route, $route === 'ecole.page.accords.index' ? [700610, 'telephone'] : 700610));
            expect([$route, preg_match('/\d{9,}/', ($this->texte)($page->querySelector('body')), $colle) ? $colle[0] : null])->toBe([$route, null]);
        }
    };
    $lireTout();
    $accord('242060000066', 'soumis', 1);
    $lireTout();
    expect(($this->texte)(($this->maPage)($this->direction)->querySelector('.demandes-page')))->toContain('+242 06 000 00 66');
    $this->post(route('ecole.page.retrait-urgent', 700610), ['rubrique' => 'telephone', 'cible' => '242060000044', 'motif' => 'Il a changé'])->assertSessionHasNoErrors();
    $lireTout();
});

test('la direction lit les clics de son seul site sur trente jours complets', function () {
    $autre = Campus::factory()->publiee()->create(['public_number' => 719991, 'public_slug' => 'rive-sud']);
    $this->get($this->site->adressePublique().'/')->assertOk();
    $this->post('/mesure', ['numero' => '700610', 'evenement' => 'rubrique', 'cible' => 'frais'])->assertNoContent();
    $this->post('/mesure', ['numero' => (string) $autre->public_number, 'evenement' => 'rubrique', 'cible' => 'photos'])->assertNoContent();
    $this->travel(1)->days();
    $this->post('/mesure', ['numero' => '700610', 'evenement' => 'rubrique', 'cible' => 'inscriptions'])->assertNoContent();
    $bilan = ($this->maPage)($this->direction)->querySelector('[data-trafic-site]');
    expect(($this->texte)($bilan))->toContain('1 page vue', 'Frais', '1 clic')->not->toContain('Photos', 'Inscription');
    expect(($this->maPage)($this->page)->querySelector('[data-trafic-site]'))->toBeNull();
    $this->travel(31)->days();
    expect(($this->texte)(($this->maPage)($this->direction)->querySelector('[data-trafic-site]')))->toContain('0 page vue')->not->toContain('Frais');
});
