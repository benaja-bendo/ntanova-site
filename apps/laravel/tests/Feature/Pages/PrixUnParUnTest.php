<?php

use App\Actions\Pages\AccordDePublication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

/* L'école donne ses prix un par un, lit ce que les familles liront, puis envoie. L'envoi garde ses contrôles : voir FraisTest. */

beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setDate(2026, 12, 20)->setTime(10, 0));
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_number' => 700640, 'public_slug' => 'cours-du-soir']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'autre_formation']);
    foreach (['Anglais', 'Espagnol', 'Un intitulé de formation bien trop long pour tenir dans une classe'] as $titre) {
        CampusProgram::factory()->for($this->site)->create(['title' => $titre, 'cycle' => 'autre_formation']);
    }
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->ecran = route('ecole.page.accords.index', [700640, 'frais']);
    $this->texte = fn (?Element $element): string => trim(preg_replace('/\s+/u', ' ', (string) $element?->textContent));
    $this->lire = fn (string $suite = ''): Element => HTMLDocument::createFromString($this->actingAs($this->direction->user)->get($this->ecran.$suite)->assertOk()->getContent(), LIBXML_NOERROR)->documentElement;
    // Comme un navigateur : tout ce que le formulaire porte, puis ce que la personne change.
    $this->remplir = function (Element $page, string $formulaire, array $champs): TestResponse {
        $form = $page->querySelector($formulaire);
        $paires = [];
        foreach ($form->querySelectorAll('input[name], select[name], textarea[name]') as $c) {
            if (in_array($c->getAttribute('type'), ['radio', 'checkbox'], true) && ! $c->hasAttribute('checked')) {
                continue;
            }
            $paires[] = urlencode($c->getAttribute('name')).'='.urlencode((string) match (strtolower($c->tagName)) {
                'select' => $c->querySelector('option[selected]')?->getAttribute('value'),
                'textarea' => $c->textContent,
                default => $c->getAttribute('value'),
            });
        }
        parse_str(implode('&', $paires), $donnees);

        return $this->actingAs($this->direction->user)->from($this->derniere ?? $this->ecran)->post($form->getAttribute('action'), array_replace_recursive($donnees, $champs));
    };
    $this->publies = function (array $prix, int $edition = 1): PublicationAgreement {
        PublicationAgreement::query()->where('campus_id', $this->site->id)->whereNull('closed_at')->update(['status' => 'remplace', 'closed_at' => now(), 'closed_by' => $this->direction->user_id]);
        $this->travel(1)->minutes();
        $agent = agentInterne()->id;
        $tarifs = array_map(fn (string $classe, int $montant): array => ['cycle' => 'autre_formation', 'classe' => $classe, 'annee' => '2026-2027', 'mode' => 'exact', 'montant' => $montant, 'periode' => 'mois'], array_keys($prix), $prix);

        return PublicationAgreement::factory()->for($this->site)->create(['status' => 'constate', 'edition' => $edition, 'verified_by' => $agent, 'verified_at' => now(), 'published_by' => $agent, 'published_at' => now(), 'observed_at' => now(),
            'membership_id' => $this->direction->id, 'author_id' => $this->direction->user_id, 'section' => RubriquePublique::Frais, 'payload' => compact('tarifs')]);
    };
    $this->noms = fn (Element $page, string $liste = '.mes-prix .liste-prix'): array => array_map($this->texte, iterator_to_array($page->querySelectorAll($liste.' h3')));
    $this->prix = function (string $suite, array $prix): TestResponse {
        $this->derniere = $this->ecran.$suite;

        return ($this->remplir)(($this->lire)($suite), 'form.un-prix', ['geste' => 'garder', 'prix' => $prix]);
    };
});

test('un prix simple : le cours, le montant, et le résumé dit ce que les familles liront', function () {
    $page = ($this->lire)();
    $choix = array_map($this->texte, iterator_to_array($page->querySelectorAll('#prix-choix option')));
    expect($choix)->toBe(['Choisir', 'Anglais', 'Espagnol', 'Toutes les formations', 'Une autre classe ou un autre cours'])
        ->and($page->querySelector('#prix-annee')->getAttribute('value'))->toBe('2026-2027')
        ->and($page->querySelector('[name="prix[periode]"][checked]')->getAttribute('value'))->toBe('mois')
        ->and($page->querySelector('a[href="'.route('ecole.page.hub', 700640).'"]'))->not->toBeNull()
        ->and(($this->texte)($page->querySelector('main')))->not->toContain('grille', 'version', 'Suivi des accords');

    ($this->prix)('', ['choix' => 'autre_formation|Anglais', 'montant' => '15 000'])->assertRedirect($this->ecran)->assertSessionHasNoErrors();
    $page = ($this->lire)();
    expect(($this->texte)($page->querySelector('.liste-prix')))->toContain('Anglais', '15 000 FCFA par mois', 'Année 2026-2027');
    expect(PublicationAgreement::query()->count())->toBe(0);

    ($this->remplir)($page, 'form[aria-labelledby=titre-envoi]', ['accord' => '1'])->assertRedirect($this->ecran)->assertSessionHasNoErrors();
    $item = PublicationAgreement::query()->sole();
    expect($item->payload['tarifs'])->toHaveCount(1)
        ->and(array_filter($item->payload['tarifs'][0], filled(...)))->toEqual(['cycle' => 'autre_formation', 'classe' => 'Anglais', 'annee' => '2026-2027', 'mode' => 'exact', 'montant' => '15000', 'periode' => 'mois'])
        ->and(($this->texte)(($this->lire)()->querySelector('main')))->toContain('Vos prix sont chez NTanova')->not->toContain('version 1', 'grille');
});

test('le même prix se copie pour d’autres cours, puis un seul se change', function () {
    ($this->prix)('', ['choix' => 'autre_formation|Anglais', 'montant' => '15000']);
    $copie = ($this->lire)('?copier=1');
    expect(array_map($this->texte, iterator_to_array($copie->querySelectorAll('fieldset label'))))->toBe(['Espagnol', 'Toutes les formations']);
    ($this->remplir)($copie, 'form.un-prix', ['geste' => 'copier', 'classes' => ['autre_formation|Espagnol'], 'autres_classes' => 'Lingala, Kituba'])->assertRedirect($this->ecran);

    ($this->prix)('?prix=2', ['montant' => '20.000 FCFA'])->assertRedirect($this->ecran);
    $page = ($this->lire)();
    expect(array_map($this->texte, iterator_to_array($page->querySelectorAll('.liste-prix h3'))))->toBe(['Anglais', 'Espagnol', 'Lingala', 'Kituba'])
        ->and(array_map($this->texte, iterator_to_array($page->querySelectorAll('.prix-dit'))))->toBe(['15 000 FCFA par mois', '20 000 FCFA par mois', '15 000 FCFA par mois', '15 000 FCFA par mois']);

    ($this->remplir)($page, 'form.mes-prix', ['oter' => 3])->assertRedirect($this->ecran);
    expect(array_map($this->texte, iterator_to_array(($this->lire)()->querySelectorAll('.liste-prix h3'))))->toBe(['Anglais', 'Espagnol', 'Lingala']);
});

test('une erreur se lit près de son champ, dit comment corriger, et rien ne s’efface', function (array $prix, string $champ, string $phrase) {
    ($this->prix)('', $prix + ['choix' => 'autre_formation|Anglais', 'montant' => '15000', 'conditions' => 'Livres non compris']);
    $page = ($this->lire)();
    $erreur = $page->querySelector('.un-prix .erreur');
    expect(($this->texte)($erreur))->toBe($phrase)
        ->and($page->querySelector('#prix-conditions')->textContent)->toBe('Livres non compris')
        ->and($page->querySelector('#prix-montant')->getAttribute('value'))->toBe(['quinze' => 'quinze', '900000000' => '900 000 000'][$prix['montant'] ?? ''] ?? '15 000');
    // Une seule fois, et le champ en cause est juste au-dessus du message.
    expect($page->querySelectorAll('.erreur')->length)->toBe(1);
    $avant = $erreur->previousElementSibling;
    expect(($avant->getAttribute('name') ?? '').$avant->innerHTML)->toContain($champ);
})->with([
    'pas un nombre' => [['montant' => 'quinze'], 'montant', 'Écrivez ce prix en chiffres, par exemple 15 000.'],
    'trop de zéros' => [['montant' => '900000000'], 'montant', 'Ce prix est trop grand. Vérifiez les zéros.'],
    'aucun cours' => [['choix' => ''], 'choix', 'Choisissez le cours ou la classe.'],
    'classe sans nom' => [['choix' => 'autre'], 'autre_classe', 'Écrivez le nom de la classe ou du cours, par exemple CM2.'],
    'autre période' => [['periode' => 'autre'], 'detail', 'Il manque le nom de cette autre période.'],
    'plus haut trop bas' => [['mode' => 'fourchette', 'maximum' => '9 000'], 'maximum', 'Le maximum doit être plus grand que le minimum.'],
    'cantine sans période' => [['cantine' => '500'], 'periode_cantine', 'Il manque la période de la cantine.'],
]);

test('changer un prix garde les autres prix déjà en ligne, et la page rechargée n’efface rien', function () {
    ($this->publies)(['Anglais' => 15000, 'Espagnol' => 18000]);
    $page = ($this->lire)();
    expect($page->querySelectorAll('.mes-prix .liste-prix li')->length)->toBe(2)->and($page->querySelector('form[aria-labelledby=titre-envoi]'))->toBeNull();

    ($this->prix)('?prix=1', ['montant' => '16000'])->assertRedirect($this->ecran);
    foreach ([1, 2] as $_) {
        $page = ($this->lire)();
        expect(array_map($this->texte, iterator_to_array($page->querySelectorAll('.mes-prix .prix-dit'))))->toBe(['16 000 FCFA par mois', '18 000 FCFA par mois']);
    }
    expect(($this->texte)($page->querySelector('form[aria-labelledby=titre-envoi]')))->toContain('remplacera tous les prix de votre page');

    // Un envoi refusé (la case oubliée) rend la liste entière.
    ($this->remplir)($page, 'form[aria-labelledby=titre-envoi]', [])->assertSessionHasErrors('accord');
    expect(($this->lire)()->querySelectorAll('.mes-prix .liste-prix li')->length)->toBe(2);
    $this->post(route('ecole.page.accords.preparer', 700640), ['geste' => 'abandonner'])->assertRedirect($this->ecran);
    expect(($this->texte)(($this->lire)()->querySelector('.mes-prix .prix-dit')))->toBe('15 000 FCFA par mois');
});

test('préparer un prix demande le même droit que l’envoyer', function () {
    $page = SchoolMembership::factory()->gestionnaire($this->site)->create();
    $this->actingAs($page->user)->post(route('ecole.page.accords.preparer', 700640), ['geste' => 'garder', 'prix' => ['choix' => 'autre', 'montant' => 1]])->assertNotFound();
});

test('un numéro congolais s’écrit sans +242 ; un numéro incomplet reste refusé', function () {
    expect(RubriquePublique::Telephone->contenu(['numero' => '06 000 00 11']))->toBe(['numero' => '242060000011'])
        ->and(RubriquePublique::Telephone->contenu(['numero' => '+242 06 000 00 11']))->toBe(['numero' => '242060000011'])
        ->and(RubriquePublique::Telephone->contenu(['numero' => '+33 6 00 00 00 11']))->toBe(['numero' => '33600000011'])
        ->and(fn () => RubriquePublique::Telephone->contenu(['numero' => '06 000 00']))->toThrow(ValidationException::class);
});

/* Une préparation laissée de côté ne remplace pas en silence ce qu'un collègue a publié depuis. */

test('des prix publiés entre-temps arrêtent une vieille liste : l’écran montre les deux, et rien ne part sans un choix', function () {
    ($this->publies)(['Anglais' => 15000]);
    ($this->prix)('?prix=1', ['montant' => '16000']);
    $vieille = ($this->lire)();
    ($this->publies)(['Anglais' => 17000, 'Espagnol' => 18000], 2);

    foreach (['', '?prix=1'] as $suite) {
        $page = ($this->lire)($suite);
        expect(($this->texte)($page->querySelector('main')))->toContain('Votre page a changé', 'Avec votre liste, un prix ne serait plus sur votre page : Espagnol.')
            ->and(($this->noms)($page, '#prix-en-ligne .liste-prix'))->toBe(['Anglais', 'Espagnol'])
            ->and(($this->texte)($page->querySelector('#ma-liste')))->toContain('Anglais', '16 000 FCFA par mois')
            ->and($page->querySelector('form[aria-labelledby=titre-envoi]'))->toBeNull();
    }
    // Un onglet resté ouvert, ou un envoi qui oublie de dire d'où il part : même refus, et la liste reste.
    foreach ([[], ['base' => null], ['preuve' => app(AccordDePublication::class)->preuve($this->site->fresh(), $this->direction, RubriquePublique::Frais)]] as $champs) {
        ($this->remplir)($vieille, 'form[aria-labelledby=titre-envoi]', ['accord' => '1'] + $champs)->assertRedirect($this->ecran);
        expect(PublicationAgreement::query()->count())->toBe(2)->and(($this->texte)(($this->lire)()->querySelector('#ma-liste')))->toContain('16 000 FCFA par mois');
    }

    // Garder sa liste, en connaissance de cause.
    ($this->remplir)(($this->lire)(), 'form.garder-ma-liste', ['geste' => 'maintenir'])->assertRedirect($this->ecran);
    $page = ($this->lire)();
    expect(($this->noms)($page))->toBe(['Anglais'])->and(($this->texte)($page->querySelector('main')))->not->toContain('Votre page a changé');
    ($this->remplir)($page, 'form[aria-labelledby=titre-envoi]', ['accord' => '1'])->assertSessionHasNoErrors();
    expect(PublicationAgreement::query()->where('edition', 3)->sole()->payload['tarifs'])->toHaveCount(1);
});

test('repartir des prix en ligne rend la liste de la page ; un choix fait trop tôt ne vaut pas pour la publication suivante', function () {
    ($this->publies)(['Anglais' => 15000]);
    ($this->prix)('?prix=1', ['montant' => '16000']);
    ($this->publies)(['Anglais' => 17000], 2);
    $choix = ($this->lire)();
    ($this->publies)(['Anglais' => 17000, 'Lingala' => 9000], 3);
    ($this->remplir)($choix, 'form.garder-ma-liste', ['geste' => 'maintenir']);
    expect(($this->texte)(($page = ($this->lire)())->querySelector('main')))->toContain('Votre page a changé', 'Lingala');

    ($this->remplir)($page, 'form.repartir', ['geste' => 'abandonner'])->assertRedirect($this->ecran);
    $page = ($this->lire)();
    expect(($this->noms)($page))->toBe(['Anglais', 'Lingala'])->and($page->querySelector('form[aria-labelledby=titre-envoi]'))->toBeNull();
});

test('les mêmes prix republiés, ou un envoi refusé, ne demandent aucun choix', function () {
    ($this->publies)(['Anglais' => 15000]);
    ($this->prix)('?prix=1', ['montant' => '16000']);
    ($this->publies)(['Anglais' => 15000], 2);
    expect(($this->texte)(($this->lire)()->querySelector('main')))->not->toContain('Votre page a changé');
});

test('un envoi refusé repris après la publication d’un collègue demande le même choix', function () {
    ($this->prix)('', ['choix' => 'autre_formation|Anglais', 'montant' => '15000']);
    ($this->remplir)(($this->lire)(), 'form[aria-labelledby=titre-envoi]', ['accord' => '1']);
    $refuse = PublicationAgreement::query()->sole();
    $refuse->forceFill(['status' => 'refuse', 'closed_at' => now(), 'closed_by' => agentInterne()->id])->save();
    expect(($this->noms)(($this->lire)('?reprendre='.$refuse->id)))->toBe(['Anglais']);
    ($this->publies)(['Espagnol' => 18000], 2);
    expect(($this->texte)(($this->lire)('?reprendre='.$refuse->id)->querySelector('main')))->toContain('Votre page a changé', 'Espagnol');
});

test('retirer un envoi pas encore en ligne rend ses prix, prêts à corriger', function () {
    ($this->prix)('', ['choix' => 'autre_formation|Anglais', 'montant' => '15000']);
    ($this->remplir)(($this->lire)('?copier=1'), 'form.un-prix', ['geste' => 'copier', 'classes' => ['autre_formation|Espagnol']]);
    ($this->remplir)(($this->lire)(), 'form[aria-labelledby=titre-envoi]', ['accord' => '1']);
    ($this->remplir)(($this->lire)(), 'form[action*="retirer"]', ['retrait' => 'on'])->assertRedirect($this->ecran)->assertSessionHas('status', 'C’est retiré. Vos prix sont toujours là : corrigez-les, puis envoyez-les de nouveau.');
    $page = ($this->lire)();
    expect(($this->noms)($page))->toBe(['Anglais', 'Espagnol'])->and($page->querySelector('form[aria-labelledby=titre-envoi]'))->not->toBeNull()
        ->and(PublicationAgreement::query()->sole()->status)->toBe('retire');
});

test('les prix en ligne ne se lisent qu’une fois, avec leur date et de quoi les changer ou les retirer', function () {
    ($this->publies)(['Anglais' => 15000, 'Espagnol' => 18000]);
    $page = ($this->lire)();
    $lu = ($this->texte)($page->querySelector('main'));
    expect(substr_count(explode('Vos envois', $lu)[0], '15 000 FCFA'))->toBe(1)->and($lu)->toContain('Aujourd’hui en ligne', 'Publication autorisée le')
        ->and($lu)->not->toContain('grille', 'version', 'séance', 'Autre formation')
        ->and($page->querySelector('form[action*="retirer"] input[name=retrait]'))->not->toBeNull();
});

test('les familles lisent le nom du cours, sans « Autre formation » devant ; la donnée et le constat ne changent pas', function () {
    $accord = ($this->publies)(['Anglais' => 15000]);
    $empreinte = $accord->empreinte();
    $page = HTMLDocument::createFromString($this->get($this->site->adressePublique().'/')->assertOk()->getContent(), LIBXML_NOERROR);
    expect(($this->texte)($page->querySelector('[data-rubrique=frais]')))->toStartWith('Anglais · 2026-2027')
        ->and($accord->fresh()->empreinte())->toBe($empreinte)->and($accord->lignes()[0])->toStartWith('Autre formation · Anglais')
        // Sans nom de cours, « Autre formation » est tout ce qu'on sait.
        ->and(RubriquePublique::Frais->affichage('Autre formation · 2026-2027 · '.fcfa('15 000 FCFA').' par mois · Livres compris'))->toStartWith('Autre formation');
});

test('un numéro trop court se dit une seule fois, sous son champ', function () {
    $ecran = route('ecole.page.accords.index', [700640, 'telephone']);
    $page = HTMLDocument::createFromString($this->actingAs($this->direction->user)->get($ecran)->getContent(), LIBXML_NOERROR);
    $this->from($ecran)->post($ecran, ['numero' => '06 000', 'accord' => '1', 'preuve' => $page->querySelector('[name=preuve]')->getAttribute('value')]);
    $page = HTMLDocument::createFromString($this->get($ecran)->getContent(), LIBXML_NOERROR);
    expect($page->querySelectorAll('main .erreur')->length)->toBe(1)->and($page->querySelector('#numero')->getAttribute('value'))->toBe('06 000')
        ->and(($this->texte)($page->querySelector('.erreur')))->toStartWith('Vérifiez le numéro');
});

test('retirer un numéro pas encore en ligne le remet dans le champ', function () {
    $ecran = route('ecole.page.accords.index', [700640, 'telephone']);
    $lire = fn (): HTMLDocument => HTMLDocument::createFromString($this->actingAs($this->direction->user)->get($ecran)->getContent(), LIBXML_NOERROR);
    $this->post($ecran, ['numero' => '06 000 00 77', 'accord' => '1', 'preuve' => $lire()->querySelector('[name=preuve]')->getAttribute('value')])->assertSessionHasNoErrors();
    $envoi = PublicationAgreement::query()->sole();
    $this->post(route('ecole.page.accords.retirer', [700640, 'telephone', $envoi->id]), ['retrait' => 'on', 'revision' => $envoi->revision])->assertSessionHasNoErrors();
    expect($lire()->querySelector('#numero')->getAttribute('value'))->toContain('06 000 00 77');
});
