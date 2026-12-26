<?php

namespace App\Support\Demandes;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\ComparerAccord;
use App\Actions\Pages\NumeroEnseigne;
use App\Actions\Rubriques\ContenuRubrique;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\PublicationAgreement;
use App\Models\User;
use App\Support\Enseignement;

/** Un accord de publication, prêt pour le bloc « demande ». Celui que NTanova a noté se publie sur son écran, avec sa preuve. */
final readonly class SuiviAccord
{
    /** @param array{qui: string, quoi: string, quand: string} $oui Qui a dit oui, à quoi, et quand. */
    private function __construct(public Demande $demande, public string $action, public ?string $arreter, public array $oui) {}

    /**
     * Ce que les familles lisent aujourd'hui, et ce qui prendra sa place ; rien quand l'accord ne reste plus à publier.
     *
     * @return array<string, mixed>|null
     */
    public static function comparaison(PublicationAgreement $item, Campus $site): ?array
    {
        return in_array($item->status, PublicationAgreement::EN_ATTENTE, true) && $item->lignes() !== [] ? app(ComparerAccord::class)->handle($item, $site) : null;
    }

    /** @param array{relecture: bool, decision: bool, publication: bool, peutPublierFondateur: bool, desaccord?: bool, suffixe?: string, place?: Place} $droits */
    public static function pour(PublicationAgreement $item, Campus $site, User $acteur, array $droits): self
    {
        $action = route('admin.accords.traiter', $item).($droits['suffixe'] ?? '');
        $envoi = ['revision' => $item->revision];
        $autre = $item->author_id !== $acteur->id;
        $soumis = $item->status === 'soumis';
        $enAttente = in_array($item->status, PublicationAgreement::EN_ATTENTE, true);
        $aDeux = $enAttente && app(NumeroEnseigne::class)->attendQuelquUn($item, $site, $acteur);
        $suite = $enAttente ? QuiAgit::accord($item, $acteur, $droits + ['aDeux' => $aDeux]) : null;
        $principal = match ($enAttente ? $suite->geste : ($item->note() && $droits['publication'] ? 'ouvrir' : null)) {
            'ouvrir' => new Geste('Ouvrir cet accord', isset($droits['place']) ? $droits['place']->sur(route('admin.accords.site', [$site, $item->section])) : route('admin.accords.site', [$site, $item->section]), lien: true),
            'verifier' => new Geste('Accepter', $action, $envoi + ['geste' => 'verifier'], 'Vérifie la portée de l’accord et chaque valeur auprès du bon établissement.', ensuite: Geste::RESTE_A_PUBLIER),
            'publier' => new Geste('Publier', $action, $envoi + ['geste' => 'publier'], 'Accepté, pas encore en ligne.', 'publier-'.$item->id),
            default => null,
        };

        return new self(
            demande: new Demande(
                id: $item->id, titre: $item->section->titre(), etat: ! empty($droits['desaccord']) && DesaccordOuvert::garde($item) ? MotsDEtat::mot('desaccord', false) : ($aDeux ? MotsDEtat::mot('a_deux', false) : $item->etat()), pastille: $item->pastille(),
                depuis: $item->note() ? 'Noté par NTanova' : 'Donné dans l’espace école',
                reponse: $item->note() && $item->confirmed_at ? 'Confirmé par l’école le '.Enseignement::date($item->confirmed_at) : null,
                ecole: ($droits['suffixe'] ?? '') === '' ? $site->institution->name : null, lieu: ($droits['suffixe'] ?? '') === '' ? Demande::lieu($site) : null,
                comparaison: self::comparaison($item, $site),
                detail: $aDeux ? AccordDePublication::NUMERO_RETIRE : null,
                principal: $principal, attend: $suite?->attend,
                ecoleId: $site->institution_id, place: $droits['place'] ?? null,
            ),
            action: $action,
            arreter: match (true) {
                $item->note() || ! $autre => null,
                $soumis => $droits['decision'] ? 'refuser' : null,
                in_array($item->status, ['verifie', ...PublicationAgreement::EN_LIGNE], true) => $droits['publication'] ? 'retirer' : null,
                default => null,
            },
            oui: self::oui($item),
        );
    }

    /** @return array{qui: string, quoi: string, quand: string} */
    private static function oui(PublicationAgreement $item): array
    {
        $fonction = $item->note() ? ContenuRubrique::FONCTIONS_ACCORD[$item->evidence['fonction'] ?? ''] ?? null : $item->mandat?->libelle();
        $moyen = $item->note() ? ContenuRubrique::CANAUX_ACCORD[$item->evidence['canal'] ?? ''] ?? null : null;

        return [
            'qui' => $fonction ?? 'Fonction non précisée',
            'quoi' => $item->section === RubriquePublique::Frais ? 'Montrer ses prix aux familles' : 'Montrer ce numéro aux familles',
            'quand' => ucfirst(trim(Demande::depuis('', $item->agreed_at, in_array($item->status, PublicationAgreement::EN_ATTENTE, true)))).($moyen ? ' · '.$moyen : ''),
        ];
    }
}
