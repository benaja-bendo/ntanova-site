<?php

use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\ChangerPublication;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Support\TelephoneCongo;
use Illuminate\Support\Facades\Storage;

it('F03.1 : normalisation téléphone, urgence D3 masque toutes sources identiques (dont enseigne) sans laisser un autre numéro d’enseigne prendre la place ni toucher un autre site, et A3 conservé sur fin ordinaire', function () {
    expect(TelephoneCongo::normaliser('+242 06 111 22 33'))->toBe('242061112233')
        ->and(TelephoneCongo::normaliser('00242-06.111.22.33'))->toBe('242061112233')
        ->and(TelephoneCongo::normaliser('06 111 22 33'))->toBe('242061112233')
        ->and(TelephoneCongo::memesNumeros('+242 06 111 22 33', '06.111.22.33'))->toBeTrue()
        ->and(TelephoneCongo::memesNumeros('06 111 22 33', '06 111 22 34'))->toBeFalse();

    $decideur = agentInterne('decideur');
    $publieur = agentInterne('publication');

    // Cas 1 (ETB-06) : numéro autorisé IDENTIQUE au numéro d'enseigne + un second site tiers utilisant le même standard
    $siteMeme = Campus::factory()->publiee()->enRelecture()->create([
        'public_number' => 730101,
        'public_slug' => 'etb06-meme',
        'city' => 'Pointe-Noire',
        'public_phone' => '242061112233',
        'public_phone_agreed_on' => '2026-12-01',
        'signboard_phone' => '242061112233',
        'surveyed_at' => now()->subDays(5),
    ]);
    $siteAutreEcole = Campus::factory()->publiee()->enRelecture()->create([
        'public_number' => 730102,
        'public_slug' => 'autre-ecole-standard',
        'city' => 'Pointe-Noire',
        'public_phone' => '242061112233',
        'public_phone_agreed_on' => '2026-12-01',
    ]);
    $mandatMeme = SchoolMembership::factory()->directeurDuSite($siteMeme)->create();

    // Avant urgence : visible en public (lien tel: et JSON-LD)
    $this->get($siteMeme->adressePublique().'/')
        ->assertOk()
        ->assertSee('tel:+242061112233', false);

    // Dépôt d'urgence avec variante locale sans indicatif ("06 111 22 33")
    $urgence = app(ProposerRubrique::class)->retirerEnUrgence(
        $mandatMeme->user,
        $siteMeme->id,
        'telephone',
        '06 111 22 33',
        'Numéro réattribué à un particulier',
        $mandatMeme->id,
    );

    // Immédiatement après dépôt (avant décision) : masqué partout sur siteMeme (aucun repli sur signboard_phone!),
    // motif privé JAMAIS exposé, et le site tiers conserve son standard
    $this->get($siteMeme->adressePublique().'/')
        ->assertOk()
        ->assertDontSee('242061112233', false)
        ->assertDontSeeText('06 111 22 33')
        ->assertDontSeeText('particulier');
    $this->get($siteAutreEcole->adressePublique().'/')
        ->assertOk()
        ->assertSee('tel:+242061112233', false);

    // Après décision et publication de l'urgence : signboard_phone nettoyé aussi -> JAMAIS de réapparition!
    app(SuivreRubrique::class)->agir($decideur, $siteMeme->id, $urgence->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierRubrique::class)->handle($publieur, $siteMeme->id, $urgence->id, 2);

    expect($siteMeme->fresh()->public_phone)->toBeNull()
        ->and($siteMeme->fresh()->signboard_phone)->toBeNull();
    $this->get($siteMeme->adressePublique().'/')
        ->assertOk()
        ->assertDontSee('242061112233', false)
        ->assertDontSeeText('particulier');

    // Cas 2 : numéros DIFFÉRENTS -> l'enseigne garde son numéro en base, mais il ne prend pas la place du numéro retiré
    $siteDiff = Campus::factory()->publiee()->enRelecture()->create([
        'public_number' => 730103,
        'public_slug' => 'etb06-diff',
        'city' => 'Pointe-Noire',
        'public_phone' => '242062223344',
        'public_phone_agreed_on' => '2026-12-01',
        'signboard_phone' => '242065556677',
        'surveyed_at' => now()->subDays(2),
    ]);
    $mandatDiff = SchoolMembership::factory()->directeurDuSite($siteDiff)->create();
    $urgenceDiff = app(ProposerRubrique::class)->retirerEnUrgence(
        $mandatDiff->user,
        $siteDiff->id,
        'telephone',
        '+242 06 222 33 44',
        'Ancien numéro autorisé erroné',
        $mandatDiff->id,
    );
    $this->get($siteDiff->adressePublique().'/')
        ->assertOk()
        ->assertDontSee('242062223344', false)
        ->assertDontSee('242065556677', false)
        ->assertDontSeeText('Numéro relevé sur l’enseigne');
    expect($siteDiff->fresh()->signboard_phone)->toBe('242065556677');

    // Cas 3 : enseigne seule (sans public_phone) -> urgence possible et masque immédiatement l'enseigne
    $siteEnseigneSeule = Campus::factory()->publiee()->enRelecture()->create([
        'public_number' => 730104,
        'public_slug' => 'etb06-enseigne-seule',
        'city' => 'Pointe-Noire',
        'signboard_phone' => '242068889900',
        'surveyed_at' => now()->subDays(3),
    ]);
    $mandatEns = SchoolMembership::factory()->directeurDuSite($siteEnseigneSeule)->create();
    $urgenceEns = app(ProposerRubrique::class)->retirerEnUrgence(
        $mandatEns->user,
        $siteEnseigneSeule->id,
        'telephone',
        '06 888 99 00',
        'Numéro d’enseigne dangereux',
        $mandatEns->id,
    );
    $this->get($siteEnseigneSeule->adressePublique().'/')
        ->assertOk()
        ->assertDontSee('242068889900', false);

    // Cas 4 (A3 conservé) : fin ORDINAIRE d'un accord (retrait normal) conserve l'enseigne avec sa provenance et sans WhatsApp
    $siteA3 = Campus::factory()->publiee()->enRelecture()->create([
        'public_number' => 730105,
        'public_slug' => 'etb06-a3-ordinaire',
        'city' => 'Pointe-Noire',
        'signboard_phone' => '242064445566',
        'surveyed_at' => now()->subDays(4),
    ]);
    $mandatA3 = SchoolMembership::factory()->directeurDuSite($siteA3)->create();
    $accordA3 = PublicationAgreement::factory()->for($siteA3)->create([
        'membership_id' => $mandatA3->id,
        'author_id' => $mandatA3->user_id,
        'section' => RubriquePublique::Telephone,
        'status' => 'constate',
        'verified_by' => $decideur->id,
        'verified_at' => now(),
        'published_by' => $publieur->id,
        'published_at' => now(),
        'observed_at' => now(),
        'payload' => ['numero' => '242064445566'],
    ]);
    app(AccordDePublication::class)->retirer($mandatA3->user, $mandatA3->id, $siteA3->id, RubriquePublique::Telephone, $accordA3->id, $accordA3->revision);

    $this->get($siteA3->adressePublique().'/')
        ->assertOk()
        ->assertSee('tel:+242064445566', false)
        ->assertSeeText('Numéro relevé sur l’enseigne, à confirmer.')
        ->assertDontSee('wa.me/242064445566', false);
});

it('F03.2 : changer les conditions d’un tarif exige un nouvel accord et un accord expiré disparaît de la fiche et des filtres', function () {
    $decideur = agentInterne('decideur');
    $publieur = agentInterne('publication');
    $site = Campus::factory()->publiee()->enRelecture()->create([
        'public_number' => 730201,
        'public_slug' => 'etb06-frais',
        'city' => 'Pointe-Noire',
    ]);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $accords = app(AccordDePublication::class);

    // 1er accord avec conditions initiales et échéance aujourd'hui
    $preuve1 = $accords->preuve($site, $mandat, RubriquePublique::Frais);
    $accord1 = $accords->donner($mandat->user, $mandat->id, $site->id, RubriquePublique::Frais, [
        'accord' => '1',
        'preuve' => $preuve1,
        'fin' => now('Africa/Brazzaville')->toDateString(),
        'tarifs' => [[
            'cycle' => 'primaire', 'annee' => '2026-2027', 'classe' => 'CM2', 'mode' => 'exact',
            'montant' => 25000, 'maximum' => null, 'periode' => 'mois', 'detail' => null, 'mois' => 9,
            'inscription' => 10000, 'reinscription' => null, 'cantine' => null, 'periode_cantine' => null,
            'conditions' => 'Paiement avant le 5 du mois',
        ]],
    ]);
    $accords->traiter($decideur, $accord1->id, 'verifier', 1);
    $accords->traiter($publieur, $accord1->id, 'publier', 2);

    // Visible avant expiration dans la fiche et dans le filtre frais 15000-30000
    $this->get($site->adressePublique().'/')->assertOk()->assertSeeText('Paiement avant le 5 du mois');
    $this->get('/ecoles?frais=15000-30000')->assertOk()->assertSeeText($site->institution->name);

    // Simuler une expiration (fin = hier) : disparaît de la fiche ET du filtre !
    $payloadExpire = $accord1->payload;
    $payloadExpire['fin'] = now('Africa/Brazzaville')->subDay()->toDateString();
    $accord1->payload = $payloadExpire;
    $accord1->fingerprint = $accord1->empreinte();
    $accord1->save();

    $this->get($site->adressePublique().'/')->assertOk()->assertDontSeeText('Paiement avant le 5 du mois');
    $this->get('/ecoles?frais=15000-30000')->assertOk()->assertDontSeeText($site->institution->name);

    // Changer uniquement les conditions sans changer le montant crée une nouvelle édition distincte exigeant un nouvel accord
    $preuve2 = $accords->preuve($site, $mandat, RubriquePublique::Frais);
    $accord2 = $accords->donner($mandat->user, $mandat->id, $site->id, RubriquePublique::Frais, [
        'accord' => '1',
        'preuve' => $preuve2,
        'tarifs' => [[
            'cycle' => 'primaire', 'annee' => '2026-2027', 'classe' => 'CM2', 'mode' => 'exact',
            'montant' => 25000, 'maximum' => null, 'periode' => 'mois', 'detail' => null, 'mois' => 9,
            'inscription' => 10000, 'reinscription' => null, 'cantine' => null, 'periode_cantine' => null,
            'conditions' => 'Paiement trimestriel exigé',
        ]],
    ]);
    expect($accord2->edition)->toBe(2)
        ->and($accord2->status)->toBe('soumis')
        ->and($accord2->fingerprint)->not->toBe($accord1->fingerprint);
});

it('F03.3 & F03.4 : deux urgences simultanées maintiennent le masquage, retrait photo masque toutes variantes et réouverture en brouillon ne rétablit aucun accord', function () {
    $decideur = agentInterne('decideur');
    $publieur = agentInterne('publication');
    $site = Campus::factory()->publiee()->enRelecture()->create([
        'public_number' => 730301,
        'public_slug' => 'etb06-medias',
        'city' => 'Pointe-Noire',
        'public_phone' => '242067778899',
        'public_phone_agreed_on' => '2026-12-01',
        'signboard_phone' => '242067778899',
    ]);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();

    // Créer un vrai fichier WebP pour tester la route média + ancienne URL
    $octetWebp = base64_decode('UklGRh4AAABXRUJQVlA4TBEAAAAvAAAAAAfQ//73v/+BiOh/AAA=');
    Storage::disk('local')->put('media/public/test-f03-cover.webp', $octetWebp);
    Storage::disk('local')->put('media/public/test-f03-cover-apercu.webp', $octetWebp);
    $sha = hash('sha256', $octetWebp);

    $media = CampusMedia::factory()->for($site)->create([
        'kind' => 'cover',
        'caption' => 'Façade sensible',
        'storage_path' => 'media/public/test-f03-cover.webp',
        'thumb_path' => 'media/public/test-f03-cover-apercu.webp',
        'sha256' => $sha,
        'thumb_sha256' => $sha,
    ]);
    $mediaVoisine = CampusMedia::factory()->for($site)->create([
        'kind' => 'gallery',
        'caption' => 'Cour voisine intacte',
        'storage_path' => 'media/public/test-f03-cover.webp',
        'thumb_path' => 'media/public/test-f03-cover-apercu.webp',
        'sha256' => $sha,
        'thumb_sha256' => $sha,
    ]);

    // F03.4 : la même personne n'ouvre qu'une demande ; l'école et NTanova gardent chacune la leur, et refuser l'une garde le numéro masqué tant que l'autre est active.
    $u1 = app(ProposerRubrique::class)->retirerEnUrgence($mandat->user, $site->id, 'telephone', '242067778899', 'Urgence 1', $mandat->id);
    $u2 = app(ProposerRubrique::class)->retirerEnUrgence($mandat->user, $site->id, 'telephone', '+242 06 777 88 99', 'Urgence 2', $mandat->id);
    expect($u2->id)->toBe($u1->id);
    $u2 = app(ProposerRubrique::class)->retirerEnUrgence(agentInterne('fondateur'), $site->id, 'telephone', '242067778899', 'Urgence 2', null);
    expect($u2->id)->not->toBe($u1->id);

    app(SuivreRubrique::class)->agir($decideur, $site->id, $u1->id, null, ['geste' => 'refuser', 'revision' => 1, 'message' => 'Doublon clos']);

    // u2 est encore ouverte -> le numéro DOIT rester masqué !
    $this->get($site->adressePublique().'/')
        ->assertOk()
        ->assertDontSee('242067778899', false)
        ->assertDontSeeText('Urgence 2');

    // F03.3 : Retrait urgent de la couverture : 404 sur nouvelle URL (grand + apercu) et ancienne URL, photo voisine intacte
    $uPhoto = app(ProposerRubrique::class)->retirerEnUrgence($mandat->user, $site->id, 'photos', $media->id, 'Visage reconnaissable', $mandat->id);
    $this->get(route('annuaire.media', [$site->public_number, $media->public_code, 'apercu']))->assertNotFound();
    $this->get(route('annuaire.media', [$site->public_number, $media->public_code, 'grand']))->assertNotFound();
    $this->get('/medias/'.$media->id.'-couverture.webp')->assertNotFound();
    $this->get(route('annuaire.media', [$site->public_number, $mediaVoisine->public_code, 'apercu']))->assertOk();

    // Retrait complet du site puis réouverture en brouillon : les accords ne reviennent JAMAIS automatiquement
    app(ChangerPublication::class)->handle($publieur, $site->id, $site->page_version, 'Retrait temporaire F03.3', true);
    $this->get($site->adressePublique().'/')->assertNotFound();
    $this->get('/partage/qr/'.$site->public_number.'.svg')->assertNotFound();

    $site->refresh();
    app(ChangerPublication::class)->handle($publieur, $site->id, $site->page_version, 'Réouverture en brouillon', false);
    $site->refresh();
    expect($site->publication)->toBe(Publication::Brouillon)
        ->and($site->public_phone)->toBeNull()
        ->and($site->signboard_phone)->toBeNull()
        ->and(PublicationAgreement::query()->where('campus_id', $site->id)->whereNull('closed_at')->exists())->toBeFalse();
});
