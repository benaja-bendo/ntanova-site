<?php

namespace App\Actions\Messages;

use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\NumeroEnseigne;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\PublicRequest;
use App\Models\User;
use App\Support\Acces\Consequence;
use App\Support\Demandes\Demande;
use App\Support\TelephoneCongo;
use DomainException;
use Illuminate\Support\Arr;

/**
 * Une demande de retrait, de la vérification à la réponse, sans quitter le message. Le retrait lui-même reste celui des pages :
 * mêmes droits, mêmes verrous, même trace.
 */
final readonly class Retirer
{
    /** Comment NTanova sait que la demande est légitime. */
    public const CONTROLES = [
        'numero' => 'Je lui ai parlé, depuis le numéro concerné', 'direction' => 'La direction de l’école, que nous connaissons déjà, le confirme', 'autre' => 'Autrement',
    ];

    public const BOUTONS = ['telephone' => 'Retirer ce numéro', 'photos' => 'Retirer cette photo', 'page' => 'Retirer toute la page'];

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
     * @return list<array{quoi: string, cible: ?string, nom: string, photo: ?CampusMedia}>
     */
    public function visibles(PublicRequest $message, ?Campus $site, User $agent): array
    {
        if ($site === null || $this->etape($message) !== 'retirer' || ! Campus::query()->publiques()->whereKey($site->id)->exists()) {
            return [];
        }
        $visibles = [];
        foreach (AvancerRetrait::concerne($message, 'telephone') ? ContenuRubrique::numerosAffiches($site) : [] as $numero) {
            if (! $this->enseigne->masque($site, $numero)) {
                $visibles[] = ['quoi' => 'telephone', 'cible' => $numero, 'nom' => (string) TelephoneCongo::lisible($numero), 'photo' => null];
            }
        }
        if (AvancerRetrait::concerne($message, 'photos')) {
            $photos = CampusMedia::query()->visibles()->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))->orderBy('sort_order')->orderBy('id')->get();
            $noms = CampusMedia::noms($photos->toBase());
            foreach ($photos as $photo) {
                $visibles[] = ['quoi' => 'photos', 'cible' => $photo->id, 'nom' => $noms[$photo->id], 'photo' => $photo];
            }
        }
        if (self::pageEntiere($message) && $agent->peutEnInterne('publier')) {
            $visibles[] = ['quoi' => 'page', 'cible' => null, 'nom' => 'Toute la page', 'photo' => null];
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
            alerte: $photo?->kind === 'logo' ? 'Le logo est le même sur toutes les pages de cette école : il partira de toutes.' : null,
            retire: true,
        );
    }

    /** @param array<string,mixed> $retrait
     * @return array<string,mixed> */
    public function rouvrir(array $retrait): array
    {
        return ($retrait['outcome'] ?? '') === 'concernee' ? Arr::only($retrait, ['outcome', 'check_kind', 'check_note', 'checked_at', 'checked_by']) : [];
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
        $retrait = $this->proposer->retirerEnUrgence($auteur, $site->id, $quoi, $cible, self::motif($message), null);
        if ($retrait->public_request_id === null) {
            $retrait->forceFill(['public_request_id' => $message->id])->save();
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
        return 'Demandé par une personne vérifiée. '.match ($message->handling['removal']['check_kind'] ?? '') {
            'numero' => 'NTanova lui a parlé depuis le numéro concerné.',
            'direction' => 'La direction de l’école l’a confirmé.',
            default => 'NTanova a vérifié autrement.',
        };
    }
}
