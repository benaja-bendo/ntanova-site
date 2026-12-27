<?php

use App\Actions\Ecoles\BlocagesDeSite;
use App\Actions\Ecoles\ComparerFiches;
use App\Actions\Ecoles\FusionnerBrouillons;
use App\Actions\Ecoles\SimulerOperationStructurelle;
use App\Actions\Messages\Traiter;
use App\Actions\Relais\GererPaieRelais;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\CampusMedia;
use App\Models\CampusProgram;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\PublicRequest;
use App\Models\RelayMission;
use App\Models\RepresentationRequest;
use App\Models\SchoolEnquiry;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\SchoolReportPhoto;
use App\Models\User;
use App\Support\MotsDuDossier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../Admin/demandes.php';

/** @return array{Campus, Campus} Deux brouillons nés de deux relevés : le premier sera rangé, le second reste. */
function deuxFiches(array $range = [], array $reste = []): array
{
    $fiche = function (string $nom, array $champs): Campus {
        $ecole = Institution::factory()->create(['name' => $nom, 'kind' => 'privee', 'acronym' => $champs['sigle'] ?? null]);
        unset($champs['sigle']);
        $site = Campus::factory()->brouillon()->create(['institution_id' => $ecole->id]);
        $site->forceFill($champs + ['city' => 'Pointe-Noire', 'facts' => []])->save();

        return $site->refresh()->load('institution');
    };

    return [$fiche('École Les Lauriers', $range), $fiche('École des Lauriers', $reste)];
}

/** @return array<string, array<string, mixed>> */
function lignesDe(Campus $range, Campus $reste): array
{
    return array_column(app(ComparerFiches::class)->handle($range->refresh(), $reste->refresh())['lignes'], null, 'cle');
}

function fusionner(Campus $range, Campus $reste, array $choix = [], ?User $agent = null): void
{
    $comparaison = app(ComparerFiches::class)->handle($range->refresh(), $reste->refresh());
    $choix += array_fill_keys(array_column(array_filter($comparaison['lignes'], fn (array $une): bool => $une['etat'] === 'choix'), 'cle'), 'reste');
    app(FusionnerBrouillons::class)->handle($agent ?? agentInterne('administrateur'), $range->id, $reste->id, $comparaison['preuve'], $choix, 'Même portail, même directrice');
}

/** Toutes les lignes de ces tables, sauf la date de leur dernière écriture. */
function etatDeLaBase(): array
{
    return collect(['campuses', 'institutions', 'campus_cycles', 'campus_programs', 'campus_media', 'school_reports', 'field_submissions', 'public_requests', 'campus_aliases', 'relay_payout_credits', 'relay_payout_transfers'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $ligne): array => array_diff_key((array) $ligne, ['updated_at' => 1, 'page_version' => 1]))->all()])->all();
}

test('deux fiches de deux relevés payés se réunissent, la paie ne bouge pas, et l’annulation rend tout', function () {
    [$range, $reste] = deuxFiches(
        ['sigle' => 'EPL', 'landmark' => 'Portail vert', 'latitude' => -4.8169, 'longitude' => 11.8954, 'position_source' => 'relais', 'located_at' => '2026-12-01 10:00', 'surveyed_at' => '2026-12-01 10:00',
            'shifts' => ['matin'], 'shifts_source' => 'terrain', 'shifts_declared_on' => '2026-12-01',
            'facts' => [['key' => 'eau', 'label' => 'Eau', 'value' => 'absent', 'source' => 'terrain', 'observed_on' => '2026-12-01', 'note' => null], ['key' => 'cloture', 'label' => 'Clôture', 'value' => 'present', 'source' => 'terrain', 'observed_on' => '2026-12-01', 'note' => null]]],
        ['landmark' => 'Face à la pharmacie', 'neighbourhood' => 'Tié-Tié', 'surveyed_at' => '2026-11-01 10:00',
            'facts' => [['key' => 'eau', 'label' => 'Eau', 'value' => 'present', 'source' => 'administration', 'observed_on' => '2026-11-01', 'note' => null], ['key' => 'cloture', 'label' => 'Clôture', 'value' => 'non_precise', 'source' => 'terrain', 'observed_on' => '2026-11-01', 'note' => null]]],
    );
    $agent = agentInterne('administrateur');
    foreach ([[$range, 'primaire'], [$range, 'college'], [$reste, 'primaire']] as [$site, $cycle]) {
        CampusCycle::factory()->create(['campus_id' => $site->id, 'cycle' => $cycle]);
    }
    $formation = CampusProgram::factory()->create(['campus_id' => $range->id, 'cycle' => 'college', 'title' => 'Classe pilote']);
    [$couvertureA, $couvertureB] = array_map(fn (Campus $site) => CampusMedia::factory()->create(['campus_id' => $site->id, 'kind' => 'cover', 'sha256' => hash('sha256', $site->id)]), [$range, $reste]);
    $galerie = CampusMedia::factory()->create(['campus_id' => $range->id, 'kind' => 'gallery', 'sha256' => hash('sha256', 'cour')]);
    foreach ([$range, $reste] as $site) {
        $relais = agentInterne('relais');
        $releves[] = $releve = SchoolReport::factory()->create(['campus_id' => $site->id, 'status' => 'rattache', 'origin' => 'relais', 'author_id' => $relais->id]);
        app(GererPaieRelais::class)->enregistrerGainInterne($agent, $relais->id, 'releve', $releve->id, 500, '2026-12-02', 'Relevé accepté');
    }
    $message = PublicRequest::factory()->create(['campus_id' => $range->id]);
    $avant = etatDeLaBase();

    $lignes = lignesDe($range, $reste);
    expect(array_map(fn (array $une): string => $une['etat'], array_intersect_key($lignes, array_flip(['nom', 'type', 'sigle', 'ville', 'quartier', 'repere', 'position', 'visite', 'horaires', 'equipement_eau', 'equipement_cloture', 'niveau_primaire', 'niveau_college']))))
        ->toBe(['nom' => 'choix', 'type' => 'pareil', 'sigle' => 'range', 'ville' => 'pareil', 'quartier' => 'reste', 'repere' => 'choix', 'position' => 'range', 'visite' => 'range', 'horaires' => 'range',
            'equipement_eau' => 'choix', 'equipement_cloture' => 'range', 'niveau_primaire' => 'pareil', 'niveau_college' => 'range'])
        ->and($lignes['nom']['reste']['source'])->toBe('source non connue')
        ->and($lignes['equipement_eau']['range'])->toMatchArray(['source' => 'vu sur place, le 1er décembre 2026'])
        ->and($lignes['photo_'.$couvertureA->id]['etat'])->toBe('choix')->and($lignes['photo_'.$galerie->id]['etat'])->toBe('range');

    fusionner($range, $reste, ['repere' => 'range', 'equipement_eau' => 'range', 'photo_'.$couvertureA->id => 'range'], $agent);
    $reste->refresh()->load('institution');
    // Chaque valeur est venue avec sa source et sa date ; ce que l'autre ne savait pas n'a rien effacé.
    expect($reste->institution->only(['name', 'acronym']))->toBe(['name' => 'École des Lauriers', 'acronym' => 'EPL'])
        ->and($reste->only(['landmark', 'neighbourhood', 'position_source', 'shifts', 'shifts_source', 'shifts_declared_on']))->toBe(['landmark' => 'Portail vert', 'neighbourhood' => 'Tié-Tié', 'position_source' => 'relais',
            'shifts' => ['matin'], 'shifts_source' => 'terrain', 'shifts_declared_on' => '2026-12-01'])
        ->and(collect($reste->facts)->mapWithKeys(fn (array $fait): array => [$fait['key'] => [$fait['value'], $fait['observed_on']]])->sortKeys()->all())->toBe(['cloture' => ['present', '2026-12-01'], 'eau' => ['absent', '2026-12-01']])
        ->and($reste->cycles()->orderBy('cycle')->pluck('cycle')->all())->toBe(['college', 'primaire'])->and($formation->fresh()->campus_id)->toBe($reste->id)
        ->and($couvertureA->fresh()->campus_id)->toBe($reste->id)->and($couvertureB->fresh()->campus_id)->toBe($range->id)->and($couvertureB->fresh()->retired_at)->toBeNull()
        ->and($galerie->fresh()->campus_id)->toBe($reste->id)->and($message->fresh()->campus_id)->toBe($reste->id)
        ->and(SchoolReport::query()->where('campus_id', $reste->id)->count())->toBe(2)
        ->and(Campus::withTrashed()->find($range->id)->trashed())->toBeTrue()->and(Institution::query()->where('name', 'École Les Lauriers')->exists())->toBeFalse()
        ->and(array_intersect_key(etatDeLaBase(), ['relay_payout_credits' => 1, 'relay_payout_transfers' => 1]))->toBe(array_intersect_key($avant, ['relay_payout_credits' => 1, 'relay_payout_transfers' => 1]));
    // Le même geste, rejoué, ne change rien de plus.
    expect(fn () => app(FusionnerBrouillons::class)->handle($agent, $range->id, $reste->id, str_repeat('a', 64), [], 'Encore'))->toThrow(HttpException::class);

    app(FusionnerBrouillons::class)->annuler($agent, $reste->id, $reste->page_version, 'Deux écoles voisines');
    expect(etatDeLaBase())->toEqual($avant)
        ->and(DB::table('publication_decisions')->orderBy('id')->pluck('action')->all())->toBe(['fusionner', 'ranger_fusion', 'annuler_fusion', 'sortir_fusion'])
        ->and(app(FusionnerBrouillons::class)->retour($reste->refresh()))->toBeNull();
});

test('un désaccord entre les deux fiches se tranche à la main, et jamais sur une page qui a changé', function () {
    [$range, $reste] = deuxFiches(['landmark' => 'Portail vert'], ['landmark' => 'Portail bleu']);
    $agent = agentInterne('administrateur');
    $preuve = app(ComparerFiches::class)->handle($range, $reste)['preuve'];
    $essai = fn (string $preuve, array $choix) => fn () => app(FusionnerBrouillons::class)->handle($agent, $range->id, $reste->id, $preuve, $choix, 'Même école');
    expect($essai($preuve, ['nom' => 'reste']))->toThrow(ValidationException::class, 'Choisis encore : Repère.');
    $reste->institution->update(['acronym' => 'EDL']);
    expect($essai($preuve, ['nom' => 'reste', 'repere' => 'reste']))->toThrow(ValidationException::class, 'L’une des deux fiches a changé');
    expect($range->fresh()->trashed())->toBeFalse();
});

test('ce qui a été retiré ne revient pas, et « retiré » se choisit comme une réponse', function () {
    [$range, $reste] = deuxFiches(['signboard_phone' => '242060000033']);
    CampusCycle::factory()->create(['campus_id' => $range->id, 'cycle' => 'primaire']);
    CampusCycle::factory()->create(['campus_id' => $reste->id, 'cycle' => 'primaire'])->forceFill(['retired_at' => now()])->save();
    CampusMedia::factory()->create(['campus_id' => $reste->id, 'kind' => 'gallery', 'sha256' => str_repeat('b', 64), 'retired_at' => now()]);
    $revenue = CampusMedia::factory()->create(['campus_id' => $range->id, 'kind' => 'gallery', 'sha256' => str_repeat('b', 64)]);
    ecriteParNtanova('rubriques', 'remplacee', ['site' => $reste, 'section' => 'telephone', 'operation' => 'retirer', 'target_key' => '242060000033', 'urgent' => true, 'urgent_reason' => 'Numéro réattribué', 'payload' => ['numero' => '242060000033']]);
    $lignes = lignesDe($range, $reste);
    expect([$lignes['enseigne']['etat'], $lignes['photo_'.$revenue->id]['etat'], $lignes['niveau_primaire']['etat']])->toBe(['laisse', 'laisse', 'choix'])
        ->and($lignes['niveau_primaire']['reste']['texte'])->toBe('Retiré');
    $reste->forceFill(['signboard_phone' => '242060000033'])->save();
    expect(lignesDe($range, $reste)['enseigne']['reste']['texte'])->toBe('Un numéro caché sur la page');
    $reste->forceFill(['signboard_phone' => null])->save();
    fusionner($range, $reste);
    expect($reste->fresh()->signboard_phone)->toBeNull()->and($revenue->fresh()->campus_id)->toBe($range->id)->and($reste->cycles()->sole()->retired_at)->not->toBeNull();
});

test('une école qui garde d’autres lieux n’est ni renommée ni rangée', function () {
    [$range, $reste] = deuxFiches(['sigle' => 'EPL']);
    Campus::factory()->publiee()->create(['institution_id' => $reste->institution_id, 'city' => 'Dolisie']);
    Campus::factory()->publiee()->create(['institution_id' => $range->institution_id, 'city' => 'Ouesso']);
    expect([lignesDe($range, $reste)['nom']['etat'], lignesDe($range, $reste)['sigle']['etat']])->toBe(['laisse', 'laisse']);
    fusionner($range, $reste);
    expect($reste->institution->fresh()->only(['name', 'acronym']))->toBe(['name' => 'École des Lauriers', 'acronym' => null])->and($range->institution->fresh()->trashed())->toBeFalse();
});

test('l’ancien numéro mène à la fiche qui reste dès qu’elle est en ligne, et le retour le rend', function () {
    [$range, $reste] = deuxFiches(['public_number' => 739901, 'public_slug' => 'les-lauriers'], ['public_number' => 739902, 'public_slug' => 'des-lauriers']);
    expect(app(BlocagesDeSite::class)->fusion($range, tap($reste->replicate()->setRelation('institution', $reste->institution), fn ($sans) => $sans->public_number = null))[0])->toContain('c’est elle qui doit rester');
    fusionner($range, $reste);
    $this->get('/ecoles/les-lauriers-739901/')->assertNotFound();
    // Un message qui cite l'ancien numéro parle de la fiche qui reste.
    $message = messageATraiter('erreur', 'ouverte');
    app(Traiter::class)->handle(agentInterne('administrateur'), $message->id, $message->row_version, 'rattacher', ['numero' => '739901']);
    expect($message->fresh()->campus_id)->toBe($reste->id);
    $message->fresh()->forceFill(['campus_id' => null])->save();
    $page = $reste->fresh()->adressePublique().'/';
    DB::table('campuses')->where('id', $reste->id)->update(['publication' => 'publiee']);
    foreach (['/ecoles/les-lauriers-739901/', '/ecoles/739901/'] as $ancienne) {
        $this->get($ancienne)->assertRedirect($page);
    }
    DB::table('campuses')->where('id', $reste->id)->update(['publication' => 'brouillon']);
    app(FusionnerBrouillons::class)->annuler(agentInterne('administrateur'), $reste->id, $reste->fresh()->page_version, 'Deux écoles');
    expect(DB::table('campus_aliases')->count())->toBe(0)->and($range->fresh()->public_number)->toBe(739901);
});

test('deux formations au même nom se gardent entières, et rien ne se perd entre les deux', function () {
    [$range, $reste] = deuxFiches();
    foreach ([$range, $reste] as $site) {
        CampusCycle::factory()->create(['campus_id' => $site->id, 'cycle' => 'superieur']);
    }
    $champs = ['cycle' => 'superieur', 'title' => 'Gestion', 'public_code' => 'gestion', 'diploma' => null, 'domain' => null, 'domain_name' => null, 'track' => null, 'schedules' => [], 'duration' => null, 'duration_unit' => null,
        'admission_level' => null, 'selection' => null, 'diploma_issuer' => null, 'details_declared_on' => null];
    $a = CampusProgram::factory()->create(['campus_id' => $range->id, 'diploma' => 'bts', 'track' => 'Comptabilité'] + $champs);
    $b = CampusProgram::factory()->create(['campus_id' => $reste->id, 'diploma' => 'licence', 'selection' => 'Concours'] + $champs);
    expect(implode(' ', app(BlocagesDeSite::class)->fusion($range, $reste)))->toContain('Chaque fiche dit de la formation « Gestion » une chose que l’autre ne dit pas');
    $b->update(['selection' => null, 'track' => 'Banque']);
    expect(app(BlocagesDeSite::class)->fusion($range, $reste))->toBe([])->and(lignesDe($range, $reste)['formation_'.$a->id]['etat'])->toBe('choix');
    fusionner($range, $reste, ['formation_'.$a->id => 'range']);
    expect([$a->fresh()->campus_id, $a->fresh()->public_code, $b->fresh()->campus_id, $b->fresh()->public_code])->toBe([$reste->id, 'gestion', $range->id, 'gestion']);
});

dataset('ce qui bloque une fusion', [
    'une page en ligne' => [fn (Campus $s) => DB::table('campuses')->where('id', $s->id)->update(['publication' => 'publiee', 'public_number' => 739903 + Campus::query()->whereNotNull('public_number')->count(), 'public_slug' => 'en-ligne']), 'n’est pas un brouillon'],
    'un compte retiré' => [fn (Campus $s) => SchoolMembership::factory()->gestionnaire($s)->retire()->create(), 'un compte est lié à ce lieu'],
    'une invitation' => [fn (Campus $s) => SchoolInvitation::factory()->gestionnaire($s)->annulee()->create(), 'une invitation a été envoyée'],
    'une direction de toute l’école' => [fn (Campus $s) => SchoolMembership::factory()->directeurEtablissement($s->institution)->create(), 'couvre toute cette école'],
    'une question de famille' => [fn (Campus $s) => SchoolEnquiry::factory()->pourSite($s)->create(), 'une famille a posé une question'],
    'un désaccord' => [fn (Campus $s) => GovernanceCase::factory()->create(['institution_id' => $s->institution_id]), 'un désaccord est ouvert'],
    'une correction à relire' => [fn (Campus $s) => ecriteParNtanova('rubriques', 'envoyee', ['site' => $s]), 'un changement attend encore'],
    'un accord en cours' => [fn (Campus $s) => accordNoteATraiter(false)->forceFill(['campus_id' => $s->id])->save(), 'un accord pour le numéro ou les prix'],
    'un prix' => [fn (Campus $s) => CampusFee::factory()->create(['campus_id' => CampusCycle::factory()->create(['campus_id' => $s->id, 'cycle' => 'primaire'])->campus_id, 'cycle' => 'primaire']), 'des prix portent un accord'],
    'un mot de la direction' => [fn (Campus $s) => DB::table('campuses')->where('id', $s->id)->update(['statement_body' => 'Bienvenue.', 'statement_stated_on' => '2026-10-01']), 'elle porte le mot de la direction'],
    'une photo retirée d’urgence' => [fn (Campus $s) => ecriteParNtanova('rubriques', 'constatee', ['site' => $s, 'section' => 'photos', 'operation' => 'retirer', 'urgent' => true, 'urgent_reason' => 'Demandé', 'target_key' => CampusMedia::factory()->create(['campus_id' => $s->id])->id]), 'une fusion ne doit pas le faire revenir'],
    'une demande de retrait' => [fn (Campus $s) => messageATraiter('retrait', 'ouverte')->forceFill(['campus_id' => $s->id])->save(), 'une demande de retrait attend'],
]);

test('chaque blocage arrête la fusion, d’un côté comme de l’autre, avec la phrase de la simulation', function (Closure $poser, string $raison) {
    foreach ([0, 1] as $cote) {
        $fiches = deuxFiches();
        $poser($fiches[$cote]);
        [$range, $reste] = array_map(fn (Campus $site): Campus => $site->fresh('institution'), $fiches);
        $raisons = app(BlocagesDeSite::class)->fusion($range, $reste);
        expect(implode(' ', $raisons))->toContain($raison)
            ->and(app(SimulerOperationStructurelle::class)->simuler($range, 'fusionner_sites', null, $reste)['risques'])->toBe($raisons)
            ->and(fn () => fusionner($range, $reste))->toThrow(ValidationException::class)->and($range->fresh()->trashed())->toBeFalse();
    }
})->with('ce qui bloque une fusion');

dataset('ce qui arrive après une fusion', [
    'un relevé' => [fn (Campus $b, Campus $a) => SchoolReport::factory()->create(['campus_id' => $b->id, 'status' => 'rattache']), 'un relevé ou un signalement est arrivé'],
    'un compte' => [fn (Campus $b, Campus $a) => SchoolMembership::factory()->gestionnaire($b)->create(), 'Un compte est lié à ce lieu'],
    'un nouveau nom' => [fn (Campus $b, Campus $a) => $b->institution->update(['name' => 'École des Grands Lauriers']), 'le nom ou une information de l’école a changé'],
    'une fiche corrigée' => [fn (Campus $b, Campus $a) => DB::table('campuses')->where('id', $b->id)->increment('page_version'), 'la fiche a changé'],
    'un message sur la fiche rangée' => [fn (Campus $b, Campus $a) => PublicRequest::factory()->create(['campus_id' => $a->id]), 'un message est arrivé sur la fiche rangée'],
]);

test('la fusion ne s’annule plus dès que quelque chose de nouveau est arrivé', function (Closure $poser, string $raison) {
    [$range, $reste] = deuxFiches();
    $agent = agentInterne('administrateur');
    fusionner($range, $reste, [], $agent);
    $reste->refresh()->load('institution');
    expect(app(FusionnerBrouillons::class)->retour($reste)['empechements'])->toBe([]);
    $poser($reste, $range);
    $reste = $reste->fresh('institution');
    expect(implode(' ', app(FusionnerBrouillons::class)->retour($reste)['empechements']))->toContain($raison)
        ->and(fn () => app(FusionnerBrouillons::class)->annuler($agent, $reste->id, $reste->page_version, 'Retour'))->toThrow(ValidationException::class)
        ->and(Campus::query()->whereKey($range->id)->exists())->toBeFalse();
})->with('ce qui arrive après une fusion');

test('l’écran compare, la relecture redit tout, et l’ancienne adresse de la fiche mène à celle qui reste', function () {
    [$range, $reste] = deuxFiches(['landmark' => 'Portail vert', 'signboard_phone' => '242060000044'], ['landmark' => 'Portail bleu']);
    $releve = SchoolReport::factory()->create(['campus_id' => $range->id, 'status' => 'rattache', 'origin' => 'relais']);
    $enseigne = SchoolReportPhoto::query()->forceCreate(['id' => (string) Str::uuid(), 'school_report_id' => $releve->id, 'role' => 'signboard', 'path' => 'releves/enseigne.jpg', 'mime' => 'image/jpeg',
        'width' => 1200, 'height' => 800, 'size' => 1000, 'sha256' => str_repeat('c', 64), 'taken_at' => '2026-12-05T09:30:00.000Z', 'subjects' => []]);
    app(GererPaieRelais::class)->enregistrerGainInterne(agentInterne('administrateur'), $releve->author_id, 'releve', $releve->id, 500, '2026-12-02', 'Relevé accepté');
    $agent = agentInterne('decideur');
    Role::Publication->preparer();
    $agent->assignRole('publication');
    $depuis = route('admin.catalogue.site', ['site' => $range, 'sim_operation' => 'fusionner_sites', 'sim_cible_site' => $reste->id]);
    $page = ouvrirEnInterne($agent, $depuis)->assertOk()->assertSeeText('Cette fiche sera rangée')->assertSeeText('Celle-ci reste')->assertSeeText('Portail vert')->assertSeeText('Portail bleu')
        ->assertSeeText('Source non connue')
        ->assertSeeText('1 gain est compté')->assertSeeText('Numéro lu sur l’enseigne')
        ->assertSee(route('admin.signalements.photo', [$releve, $enseigne]))->assertSeeText('Pas encore de photo');
    preg_match('/name="preuve" value="([0-9a-f]{64})"/', $page->getContent(), $lu);
    $champs = ['formulaire' => 'fusionner', 'reste' => $reste->id, 'preuve' => $lu[1], 'choix' => ['nom' => 'reste', 'repere' => 'range'], 'motif' => 'Même directrice'];
    $this->from($depuis)->post(route('admin.catalogue.fusionner', $range), ['choix' => ['nom' => 'reste']] + $champs)->assertSessionHasErrors(['fusion' => 'Choisis encore : Repère.', 'choix.repere' => 'Choisis ce qu’il faut garder.']);
    $lecture = $this->from($depuis)->post(route('admin.catalogue.fusionner', $range), $champs);
    $this->get($lecture->headers->get('Location'))->assertOk()->assertSeeText('Repère : « Portail vert » est gardé, « Portail bleu » est écarté.')->assertSeeText('1 relevé ou signalement suit la fiche qui reste');
    relireEtConfirmer(route('admin.catalogue.fusionner', $range), $champs)->assertRedirect(route('admin.catalogue.site', $reste));
    $this->get(route('admin.catalogue.site', $range))->assertRedirect(route('admin.catalogue.site', $reste));
    ouvrirEnInterne($agent, route('admin.catalogue.site', $reste))->assertOk()->assertSeeText('Annuler la fusion')->assertSeeText('Fiches réunies')->assertSeeText('« Portail vert » est gardé');
    // Un compte sans droit interne n'apprend rien de cette adresse.
    $this->actingAs(User::factory()->create())->get(route('admin.catalogue.site', $range))->assertDontSee($reste->id);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    relireEtConfirmer(route('admin.catalogue.fusionner.annuler', $reste), ['formulaire' => 'annuler-fusion', 'version' => $reste->fresh()->page_version, 'motif' => 'Deux écoles'])->assertSessionHasNoErrors();
    ouvrirEnInterne($agent, route('admin.catalogue.site', $range))->assertOk()->assertSeeText('École Les Lauriers');
    ouvrirEnInterne($agent, route('admin.historique', ['site' => $range->id]))->assertOk()->assertSeeText('Fiche rangée')->assertSeeText('Fiche ressortie');
});

test('confirmée dans un onglet, la fusion se dit déjà faite dans l’autre, dans un sens comme dans l’autre', function (bool $inverse) {
    [$range, $reste] = deuxFiches();
    $this->actingAs($agent = agentInterne('administrateur'))->withSession(preuveDeSecondFacteur($agent));
    $relire = function (Campus $a, Campus $b): array {
        $champs = ['formulaire' => 'fusionner', 'reste' => $b->id, 'preuve' => app(ComparerFiches::class)->handle($a, $b, true)['preuve'], 'choix' => ['nom' => 'reste'], 'motif' => 'Même directrice'];
        $cle = basename((string) $this->from(route('admin.catalogue.site', $a))->post(route('admin.catalogue.fusionner', $a), $champs)->headers->get('Location'));

        return [route('admin.catalogue.fusionner', $a), ['relecture' => $cle]];
    };
    $onglets = [$relire($range, $reste), $inverse ? $relire($reste, $range) : $relire($range, $reste)];
    $this->post(...$onglets[0])->assertRedirect(route('admin.catalogue.site', $reste));
    $avant = etatDeLaBase();
    $this->followingRedirects()->post(...$onglets[1])->assertOk()->assertSeeText('C’est déjà fait : l’autre fiche a été rangée avec celle-ci. Rien d’autre n’a changé.')->assertSeeText('Annuler la fusion');
    expect(etatDeLaBase())->toEqual($avant)->and(DB::table('publication_decisions')->where('action', FusionnerBrouillons::FAIT)->count())->toBe(1);
})->with(['le même geste' => false, 'le geste inverse' => true]);

test('une fiche déjà rangée ne dit rien à qui ne peut pas la réunir', function (string $role) {
    [$range, $reste] = deuxFiches();
    fusionner($range, $reste);
    $this->actingAs($agent = agentInterne($role))->withSession(preuveDeSecondFacteur($agent));
    $reponse = $this->post(route('admin.catalogue.fusionner', $range), ['relecture' => str_repeat('A', 24)]);
    expect($reponse->getStatusCode())->toBeIn([403, 404])->and((string) $reponse->headers->get('Location').$reponse->getContent())->not->toContain($reste->id);
})->with(['relecteur', 'decideur', 'publication', 'relais']);

test('sans décider et publier, aucune fusion, même par l’adresse directe', function (string $role) {
    [$range, $reste] = deuxFiches();
    $agent = $role === 'ecole' ? SchoolMembership::factory()->create()->user : agentInterne($role);
    $this->actingAs($agent)->withSession($role === 'ecole' ? [] : preuveDeSecondFacteur($agent));
    $this->post(route('admin.catalogue.fusionner', $range), ['reste' => $reste->id, 'preuve' => str_repeat('a', 64), 'motif' => 'Essai direct'])->assertForbidden();
    $this->post(route('admin.catalogue.fusionner.annuler', $reste), ['version' => 0, 'motif' => 'Essai direct'])->assertForbidden();
    if ($role !== 'decideur') {
        $photo = CampusMedia::factory()->create(['campus_id' => $range->id]);
        $this->get(route('admin.catalogue.photo', [$range, $photo]))->assertForbidden();
    }
    expect(fn () => fusionner($range, $reste, [], $agent))->toThrow(HttpException::class)->and($range->fresh()->trashed())->toBeFalse();
})->with(['relecteur', 'decideur', 'publication', 'gestionnaire_acces', 'assistance', 'relais', 'ecole']);

test('une ancienne visite de relais restée ouverte ne bloque pas la fusion : ni effacée, ni close, et l’annulation la laisse', function () {
    [$range, $reste] = deuxFiches();
    $agent = agentInterne('administrateur');
    $relais = agentInterne('relais');
    RelayMission::query()->forceCreate(['relay_id' => $relais->id, 'campus_id' => $range->id, 'title' => 'Vérifier le lieu', 'city' => 'Pointe-Noire', 'amount_xaf' => 500, 'status' => 'ouverte', 'assigned_by' => $agent->id]);
    $lire = fn (): array => array_map(fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), ['relay_missions', 'relay_payout_credits', 'relay_payout_transfers']);
    $avant = $lire();
    fusionner($range, $reste, [], $agent);
    expect($range->fresh()->trashed())->toBeTrue()->and($lire())->toBe($avant);
    ouvrirEnInterne($agent, route('admin.relais.voir', $relais))->assertOk();
    app(FusionnerBrouillons::class)->annuler($agent, $reste->id, $reste->fresh()->page_version, 'Deux écoles');
    expect($range->fresh()->trashed())->toBeFalse()->and($lire())->toBe($avant);
});

test('l’origine de la fiche rangée suit ses renseignements, sous son nom, et l’annulation rend les notes d’avant', function () {
    $appel = ['origin' => 'signalement', 'source_label' => 'Appel d’une voisine', 'source_reference' => 'NT-APPEL', 'source_date' => '2026-12-01', 'saisi_le' => '2026-12-02'];
    $directeur = ['origin' => 'declaration_ecole', 'source_label' => 'Lettre du directeur', 'source_reference' => 'NT-LETTRE', 'source_date' => '2026-11-10', 'saisi_le' => '2026-11-12'];
    [$range, $reste] = deuxFiches(['landmark' => 'Portail vert', 'profile_source' => 'signalement', 'profile_declared_on' => '2026-12-01', 'provenance_notes' => [$appel]],
        ['neighbourhood' => 'Tié-Tié', 'profile_source' => 'declaration_ecole', 'profile_declared_on' => '2026-11-10', 'provenance_notes' => [$directeur]]);
    $agent = agentInterne('administrateur');
    $avant = etatDeLaBase();
    // L'écran ne dit plus « source non connue » de ce que la fiche a noté.
    expect([lignesDe($range, $reste)['repere']['range']['source'], lignesDe($range, $reste)['quartier']['reste']['source']])->toBe(['voir l’origine de la fiche', 'voir l’origine de la fiche']);
    $comparer = route('admin.catalogue.site', ['site' => $range, 'sim_operation' => 'fusionner_sites', 'sim_cible_site' => $reste->id]);
    $tete = (string) Str::of(ouvrirEnInterne(agentInterne('decideur'), $comparer)->assertOk()->getContent())->between('data-fusion=', '</dl>');
    expect($tete)->toContain('Appel d’une voisine')->toContain('Lettre du directeur');

    fusionner($range, $reste, [], $agent);
    [$sienne, $venue] = $reste->fresh()->provenance_notes;
    expect($sienne)->toBe($directeur)->and($venue)->toMatchArray($appel)->and($venue['fiche'])->toContain('École Les Lauriers')->and($venue['repris'])->toBe(['Repère'])
        // Reprendre une origine ne fait pas dire à la page que l'école l'a déclarée.
        ->and($reste->fresh()->only(['profile_source', 'profile_declared_on']))->toBe($reste->only(['profile_source', 'profile_declared_on']));
    ouvrirEnInterne($agent, route('admin.catalogue.site', $reste))->assertOk()->assertSeeText('Repris de « École Les Lauriers')->assertSeeText('Appel d’une voisine')->assertSeeText('Lettre du directeur');
    ouvrirEnInterne($agent, route('admin.catalogue.publier.voir', $reste))->assertOk()->assertViewHas('ecrit', fn (array $ecrit): bool => $ecrit['source_reference'] === 'NT-LETTRE');

    app(FusionnerBrouillons::class)->annuler($agent, $reste->id, $reste->fresh()->page_version, 'Deux écoles');
    expect(etatDeLaBase())->toEqual($avant);
});

test('une fiche sans note ne prend pas celle de l’autre pour la sienne au moment de publier', function () {
    [$range, $reste] = deuxFiches(['landmark' => 'Portail vert', 'origin' => 'relais', 'profile_source' => 'declaration_ecole', 'profile_declared_on' => '2026-12-01']);
    $agent = agentInterne('administrateur');
    $avant = etatDeLaBase();
    fusionner($range, $reste, [], $agent);
    // La fiche rangée n'avait que sa source et sa date : elles deviennent une note.
    expect($reste->fresh()->provenance_notes)->toHaveCount(1)->and($reste->fresh()->provenance_notes[0])->toMatchArray(['origin' => 'declaration_ecole', 'source_date' => '2026-12-01', 'repris' => ['Repère']])
        ->and($reste->fresh()->profile_source)->toBeNull();
    ouvrirEnInterne($agent, route('admin.catalogue.publier.voir', $reste))->assertOk()->assertViewHas('ecrit', fn (array $ecrit): bool => array_filter($ecrit) === []);
    app(FusionnerBrouillons::class)->annuler($agent, $reste->id, $reste->fresh()->page_version, 'Deux écoles');
    expect(etatDeLaBase())->toEqual($avant);
});

test('un brouillon né d’un relevé dit encore, une fois rangé, qu’il a été relevé sur place', function () {
    [$range, $reste] = deuxFiches(['landmark' => 'Portail vert', 'origin' => 'relais'], ['origin' => 'administration']);
    expect(lignesDe($range, $reste)['repere']['range']['source'])->toBe('voir l’origine de la fiche')->and(lignesDe($range, $reste)['nom']['reste']['source'])->toBe('source non connue');
    fusionner($range, $reste);
    $lignes = MotsDuDossier::provenance($reste->fresh());
    expect($lignes)->toHaveCount(2)->and($lignes[1])->toContain('Repris de « École Les Lauriers')->toContain('pour : Repère')->toContain('Relevée sur place')->not->toContain('non précisée');
});

/** La fiche rangée garde ses demandes terminées : aucun écran de l'administration ne doit buter sur elle. */
test('les écrans qui listent d’anciennes demandes s’ouvrent encore après une fusion', function () {
    [$range, $reste] = deuxFiches();
    $agent = agentInterne('administrateur');
    ecriteParNtanova('rubriques', 'constatee', ['site' => $range]);
    ecriteParNtanova('rubriques', 'refusee', ['site' => $range]);
    RelayMission::query()->forceCreate(['relay_id' => agentInterne('relais')->id, 'campus_id' => $range->id, 'title' => 'Vérifier le lieu', 'city' => 'Pointe-Noire', 'status' => 'terminee', 'assigned_by' => $agent->id, 'closed_by' => $agent->id, 'closed_at' => now()]);
    RepresentationRequest::factory()->create(['campus_id' => $range->id, 'status' => 'retiree']);
    fusionner($range, $reste, [], $agent);
    foreach (['admin', 'admin.catalogue.index', 'admin.historique', 'admin.publication.index', 'admin.representation.index', 'admin.rubriques.index', 'admin.formations.index',
        'admin.gouvernance.index', 'admin.signalements.index', 'admin.trafic.index', 'admin.accords', 'admin.relecture', 'admin.paie.index', 'admin.messages.index'] as $ecran) {
        // Certaines anciennes listes renvoient vers « À traiter », ouverte ici aussi.
        expect(ouvrirEnInterne($agent, route($ecran))->status())->toBeIn([200, 302], $ecran);
    }
    ouvrirEnInterne($agent, route('admin.historique', ['site' => $range->id]))->assertOk();
    // Un numéro ancien cité dans un message désigne la fiche qui reste.
    expect(FusionnerBrouillons::suite($range->id))->toBe($reste->id)->and(FusionnerBrouillons::suite($reste->id))->toBeNull();
});
