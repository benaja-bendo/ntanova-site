<?php

namespace App\Actions\Messages;

use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\NumeroEnseigne;
use App\Actions\Pages\RenseignementsPublics;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\PublicRequest;
use App\Models\User;
use App\Support\Acces\Consequence;
use App\Support\Demandes\Demande;
use App\Support\TelephoneCongo;
use DomainException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Une demande de retrait, de la vérification à la réponse, sans quitter le message. Le retrait lui-même reste celui des pages :
 * mêmes droits, mêmes verrous, même trace.
 */
final readonly class Retirer
{
    /** Comment NTanova sait que la demande est légitime. */
    public const CONTROLES = [
        'numero' => 'Je lui ai parlé, depuis le numéro concerné', 'direction' => 'La direction de l’école, que nous connaissons déjà, le confirme', 'autre' => 'Par un autre moyen',
    ];

    public const BOUTONS = ['telephone' => 'Retirer ce numéro', 'photos' => 'Retirer cette photo', 'mot_direction' => 'Retirer ce mot', 'page' => 'Retirer toute la page'];

    public function __construct(
        private ProposerRubrique $proposer,
        private PublierRubrique $publier,
        private ChangerPublication $pages,
        private AvancerRetrait $avancer,
        private NumeroEnseigne $enseigne,
    ) {}

    public function etape(PublicRequest $message): ?string
    {
        return match (true) {
            $message->kind !== 'retrait' || (bool) $message->decision => null,
            ! isset($message->handling['removal']['outcome']) => 'verifier',
            $this->avancer->enAttente($message) !== null => 'confirmer',
            default => 'retirer',
        };
    }

    /**
     * Ce que les familles voient encore et que cette demande peut faire retirer.
     *
     * @return list<array{quoi: string, cible: ?string, nom: string, photo: ?CampusMedia, texte: ?string}>
     */
    public function visibles(PublicRequest $message, ?Campus $site, User $agent): array
    {
        return $this->etape($message) === 'retirer' ? $this->montres($message, $site, $agent) : [];
    }

    /**
     * Les autres textes de la page, pour une information qui n'a pas de bouton : ce qu'ils disent, et où les corriger.
     * Aucun écran ne sait si l'un d'eux parle de cette personne : il les montre, il ne conclut pas.
     *
     * @return list<array{nom: string, texte: string, rubrique: string}>
     */
    public function textes(PublicRequest $message, ?Campus $site): array
    {
        if ($this->etape($message) !== 'retirer' || in_array($message->contenu()['aRetirer'] ?? '', ['tel', 'photo', 'fiche'], true) || ! self::enLigne($site)) {
            return [];
        }
        $page = RenseignementsPublics::lire($site);
        $textes = [['Repère', $site->landmark, 'localisation'], ['Présentation des cours', $site->curriculum_note, 'enseignement']];
        foreach ($page['inscriptions'] as $dossier) {
            $textes[] = ['Admissions '.($dossier['school_year'] ?? ''), $dossier['where_to_apply'] ?? null, 'admissions'];
        }
        foreach ($page['actualites'] as $article) {
            $textes[] = ['Actualité', implode(' · ', array_filter([$article['title'] ?? null, $article['body'] ?? null])), 'actualites'];
        }
        foreach ($page['equipements'] as $fait) {
            $textes[] = ['Équipement : '.$fait['nom'], $fait['note'], 'equipements'];
        }
        foreach ($page['capacites'] as $annonce) {
            $textes[] = ['Places et effectifs : '.$annonce['classe'], $annonce['precision'], 'places_effectifs'];
        }

        return array_values(array_map(fn (array $un): array => ['nom' => trim($un[0]), 'texte' => (string) $un[1], 'rubrique' => $un[2]],
            array_filter($textes, fn (array $un): bool => filled($un[1]))));
    }

    /** Un retrait est fait, et cette personne parlait peut-être d'autre chose encore. */
    public function autreChose(PublicRequest $message, ?Campus $site, User $agent): bool
    {
        return $message->decision === 'retiree' && AvancerRetrait::verifiee($message) && ($message->contenu()['aRetirer'] ?? '') !== 'fiche'
            && ($this->montres($message, $site, $agent) !== [] || (self::enLigne($site) && ! in_array($message->contenu()['aRetirer'] ?? '', ['tel', 'photo'], true)));
    }

    /** @phpstan-assert-if-true Campus $site */
    private static function enLigne(?Campus $site): bool
    {
        return $site !== null && Campus::query()->publiques()->whereKey($site->id)->exists();
    }

    /** @return list<array{quoi: string, cible: ?string, nom: string, photo: ?CampusMedia, texte: ?string}> */
    private function montres(PublicRequest $message, ?Campus $site, User $agent): array
    {
        if (! self::enLigne($site)) {
            return [];
        }
        $visibles = [];
        foreach (AvancerRetrait::concerne($message, 'telephone') ? ContenuRubrique::numerosAffiches($site) : [] as $numero) {
            if (! $this->enseigne->masque($site, $numero)) {
                $visibles[] = ['quoi' => 'telephone', 'cible' => $numero, 'nom' => (string) TelephoneCongo::lisible($numero), 'photo' => null, 'texte' => null];
            }
        }
        if (AvancerRetrait::concerne($message, 'photos')) {
            $photos = self::photos($site);
            $noms = CampusMedia::noms($photos);
            foreach ($photos as $photo) {
                $visibles[] = ['quoi' => 'photos', 'cible' => $photo->id, 'nom' => $noms[$photo->id], 'photo' => $photo, 'texte' => null];
            }
        }
        if (AvancerRetrait::concerne($message, 'mot_direction') && ($mot = RenseignementsPublics::mot($site)) !== null) {
            $visibles[] = ['quoi' => 'mot_direction', 'cible' => 'mot', 'nom' => 'Le mot de la direction', 'photo' => null, 'texte' => $mot];
        }
        if (self::pageEntiere($message) && $agent->peutEnInterne('publier')) {
            $visibles[] = ['quoi' => 'page', 'cible' => null, 'nom' => 'Toute la page', 'photo' => null, 'texte' => null];
        }

        return $visibles;
    }

    /** @param array<string,mixed> $champs */
    public function handle(PublicRequest $message, string $geste, array $champs, User $auteur): void
    {
        $etape = $this->etape($message);
        if ($etape === 'verifier' && in_array($geste, ['verifier', 'verification_impossible'], true)) {
            $this->verifier($message, $geste, $champs);
        } elseif ($etape === 'retirer' && $geste === 'retirer') {
            $this->retirer($message, (string) ($champs['quoi'] ?? ''), (string) ($champs['cible'] ?? ''), $auteur);
        } elseif ($etape === 'retirer' && $geste === 'fait') {
            $this->constater($message, $champs, $auteur);
        } elseif ($geste === 'autre_chose' && $message->decision === 'retiree' && AvancerRetrait::verifiee($message)) {
            // La vérification reste : seule l'étape du retrait se rouvre.
            $message->decision = null;
            $message->handling = ['removal' => $this->rouvrir($message->handling['removal'])] + $message->handling;
        } else {
            throw new DomainException($etape === 'verifier' && $geste === 'retirer'
                ? 'Vérifie d’abord qui demande ce retrait.' : 'Ce geste ne correspond plus à cette demande. Relis où elle en est.');
        }
    }

    /** Ce que le bouton va faire, dit avant. */
    public function consequence(PublicRequest $message, string $quoi, string $cible, User $agent): Consequence
    {
        $site = Campus::query()->with('institution')->findOrFail($message->campus_id);
        $photo = $quoi === 'photos' ? CampusMedia::query()->find($cible) : null;
        $seul = $agent->peutEnInterne('publier_sans_compte') || $quoi === 'page';
        [$titre, $phrase] = match ($quoi) {
            'telephone' => ['Retirer ce numéro', 'Les familles ne verront plus le numéro '.TelephoneCongo::lisible($cible).', tout de suite.'],
            'photos' => ['Retirer cette photo', 'Les familles ne verront plus '.($photo?->kind === 'logo' ? 'le logo' : 'cette photo').', tout de suite.'],
            'mot_direction' => ['Retirer le mot de la direction', 'Les familles ne verront plus ce mot, tout de suite.'],
            default => ['Retirer toute la page', 'Les familles ne trouveront plus cette école sur le site, tout de suite.'],
        };

        return new Consequence(
            titre: $titre, phrase: $phrase,
            reperes: ['École' => implode(' · ', array_filter([$site->institution->name, Demande::lieu($site)])),
                'Demande vérifiée' => self::CONTROLES[$message->handling['removal']['check_kind'] ?? ''] ?? 'Oui'],
            bouton: self::BOUTONS[$quoi] ?? $titre,
            details: array_values(array_filter([
                $quoi === 'page' ? 'Ses photos, ses prix, ses numéros et ses formations partent avec la page.' : null,
                $seul ? 'La demande de cette personne compte comme première décision, la tienne comme seconde.' : 'Une autre personne devra confirmer ce retrait.',
                'Pour revenir en arrière, il faudra deux personnes.',
            ])),
            alerte: match (true) {
                $photo?->kind === 'logo' => 'Le logo est le même sur toutes les pages de cette école : il partira de toutes.',
                $quoi === 'mot_direction' && $site->institution->campuses()->active()->count() > 1 => 'Ce mot est le même sur toutes les pages de cette école : il partira de toutes.',
                default => null,
            },
            citation: $quoi === 'mot_direction' ? RenseignementsPublics::mot($site) : null,
            image: $photo === null ? null : ['url' => route('annuaire.media', [$site->public_number, $photo->public_code, 'apercu']), 'alt' => (string) $photo->alt_text,
                'nom' => $this->nomDePhoto($photo, $site), 'largeur' => $photo->width, 'hauteur' => $photo->height],
            retire: true,
        );
    }

    /** @param array<string,mixed> $retrait
     * @return array<string,mixed> */
    public function rouvrir(array $retrait): array
    {
        return ($retrait['outcome'] ?? '') === 'concernee' ? Arr::only($retrait, ['outcome', 'check_kind', 'check_note', 'checked_at', 'checked_by']) : [];
    }

    /** Le même nom que dans la liste : « Photo de galerie 2 ». */
    private function nomDePhoto(CampusMedia $photo, Campus $site): string
    {
        return CampusMedia::noms(self::photos($site))[$photo->id] ?? 'Photo';
    }

    /** @return Collection<int, CampusMedia> */
    private static function photos(Campus $site): Collection
    {
        return CampusMedia::query()->visibles()->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))
            ->orderBy('sort_order')->orderBy('id')->get()->toBase();
    }

    /** Ce qui est déjà parti, en une phrase. */
    public static function parti(CampusSectionProposal $retrait): string
    {
        return match ($retrait->section) {
            'telephone' => 'Le numéro '.TelephoneCongo::lisible($retrait->target_key).' est déjà retiré.',
            'mot_direction' => 'Le mot de la direction est déjà retiré.',
            default => 'Une photo est déjà retirée.',
        };
    }

    private static function pageEntiere(PublicRequest $message): bool
    {
        return ($message->handling['removal']['check_kind'] ?? '') === 'direction' && ($message->contenu()['aRetirer'] ?? '') === 'fiche';
    }

    /** @param array<string,mixed> $champs */
    private function verifier(PublicRequest $message, string $geste, array $champs): void
    {
        $instant = now()->toIso8601String();
        if ($geste === 'verification_impossible') {
            $message->decision = 'impossible_a_verifier';
            $message->handling = ['removal' => ['outcome' => 'impossible', 'checked_at' => $instant]] + $message->handling;

            return;
        }
        $controle = $champs['controle'] ?? '';
        $precisions = $champs['precisions'] ?? null;
        if (! isset(self::CONTROLES[$controle])) {
            throw new DomainException('Dis d’abord comment tu as vérifié qui écrit.');
        }
        if ($controle === 'autre' && blank($precisions)) {
            throw new DomainException('Écris en quelques mots comment tu as vérifié.');
        }
        if (($message->contenu()['aRetirer'] ?? '') === 'fiche' && $controle !== 'direction') {
            throw new DomainException('Pour retirer toute la page, c’est la direction de l’école qui doit confirmer.');
        }
        $message->handling = ['removal' => ['outcome' => 'concernee', 'check_kind' => $controle,
            'check_note' => $controle === 'autre' ? $precisions : null, 'checked_at' => $instant]] + $message->handling;
    }

    private function retirer(PublicRequest $message, string $quoi, string $cible, User $auteur): void
    {
        $site = $message->campus_id ? Campus::query()->find($message->campus_id) : null;
        if ($site === null) {
            throw new DomainException('Dis d’abord de quelle école il s’agit.');
        }
        if ($quoi === 'page') {
            if (! self::pageEntiere($message)) {
                throw new DomainException('Toute la page ne se retire que si la direction de l’école l’a demandé.');
            }
            $this->pages->handle($auteur, $site->id, $site->page_version, self::motif($message), true, demandee: true);
            $this->avancer->noter($message, $auteur);

            return;
        }
        if (! isset(self::BOUTONS[$quoi]) || ! AvancerRetrait::concerne($message, $quoi)) {
            throw new DomainException('Cette personne n’a pas demandé de retirer cela.');
        }
        if ($quoi === 'mot_direction' && blank($site->statement_body)) {
            throw new DomainException('Le mot de la direction n’est déjà plus sur la page.');
        }
        $retrait = $this->proposer->retirerEnUrgence($auteur, $site->id, $quoi, $cible, self::motif($message), null, $message);
        if ($retrait->public_request_id === null) {
            // Un retrait déjà ouvert pour une autre raison : il doit dire, même sans ce message, qu'une personne l'a demandé.
            $retrait->forceFill(['public_request_id' => $message->id, 'urgent_reason' => $retrait->surDemande() ? $retrait->urgent_reason : self::motif($message).' '.$retrait->urgent_reason])->save();
        }
        // La demande vérifiée est la première décision. Seul le fondateur peut prendre la seconde sur son propre retrait.
        if ($auteur->peutEnInterne('publier_sans_compte')) {
            $this->publier->clorePourDemande($auteur, $retrait->id, $message);
            $this->avancer->finir($message, $auteur);
        }
    }

    /** L'information n'a pas de bouton : un texte, un prix. La personne qui l'a retirée l'a relu. @param array<string,mixed> $champs */
    private function constater(PublicRequest $message, array $champs, User $auteur): void
    {
        if (($restes = $this->avancer->restes($message)) !== []) {
            throw new DomainException('Ce numéro reste écrit dans : '.implode(', ', $restes).'. Corrige d’abord ce texte.');
        }
        if ($this->avancer->revenu($message)) {
            throw new DomainException('Cette information se voit encore sur la page.');
        }
        if (empty($champs['relu'])) {
            throw new DomainException('Relis la page, puis coche la case.');
        }
        $this->avancer->noter($message, $auteur);
    }

    /** Ce que garde le retrait. Ni nom, ni texte, ni référence : il survit au message. */
    private static function motif(PublicRequest $message): string
    {
        return CampusSectionProposal::SUR_DEMANDE.' '.match ($message->handling['removal']['check_kind'] ?? '') {
            'numero' => 'NTanova lui a parlé depuis le numéro concerné.',
            'direction' => 'La direction de l’école l’a confirmé.',
            default => 'NTanova a vérifié son identité par un autre moyen.',
        };
    }
}
