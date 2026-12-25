<?php

namespace App\Support\Demandes;

use App\Actions\Pages\ComparerAccord;
use App\Models\Campus;
use App\Models\PublicationAgreement;
use App\Models\User;

/** Un accord de publication, prêt pour le bloc « demande ». Celui que NTanova a noté se publie sur son écran, avec sa preuve. */
final readonly class SuiviAccord
{
    private function __construct(public Demande $demande, public string $action, public ?string $arreter) {}

    /**
     * Ce que les familles lisent aujourd'hui, et ce qui prendra sa place ; rien quand l'accord ne reste plus à publier.
     *
     * @return array<string, mixed>|null
     */
    public static function comparaison(PublicationAgreement $item, Campus $site): ?array
    {
        return in_array($item->status, PublicationAgreement::EN_ATTENTE, true) && $item->lignes() !== [] ? app(ComparerAccord::class)->handle($item, $site) : null;
    }

    /** @param array{relecture: bool, decision: bool, publication: bool, peutPublierFondateur: bool, suffixe?: string, place?: Place} $droits */
    public static function pour(PublicationAgreement $item, Campus $site, User $acteur, array $droits): self
    {
        $action = route('admin.accords.traiter', $item).($droits['suffixe'] ?? '');
        $envoi = ['revision' => $item->revision];
        $autre = $item->author_id !== $acteur->id;
        $soumis = $item->status === 'soumis';
        $suite = QuiAgit::accord($item, $acteur, $droits);
        $principal = match ($suite->geste) {
            'ouvrir' => new Geste('Ouvrir cet accord', isset($droits['place']) ? $droits['place']->sur(route('admin.accords.site', [$site, $item->section])) : route('admin.accords.site', [$site, $item->section]), lien: true),
            'verifier' => new Geste('Valider la vérification', $action, $envoi + ['geste' => 'verifier'], 'Vérifie la portée de l’accord et chaque valeur auprès du bon établissement.', ensuite: Geste::RESTE_A_PUBLIER),
            'publier' => new Geste('Publier cette version', $action, $envoi + ['geste' => 'publier']),
            default => null,
        };

        return new self(
            demande: new Demande(
                id: $item->id, titre: $item->section->titre(), etat: $item->etat(), pastille: $item->pastille(),
                depuis: Demande::depuis('Accord donné', $item->agreed_at, true), origine: $item->note() ? 'Noté par NTanova' : 'Donné dans l’espace école',
                comparaison: self::comparaison($item, $site),
                principal: $principal, attend: $suite->attend,
            ),
            action: $action,
            arreter: match (true) {
                $item->note() || ! $autre => null,
                $soumis => $droits['decision'] ? 'refuser' : null,
                default => $droits['publication'] ? 'retirer' : null,
            },
        );
    }
}
