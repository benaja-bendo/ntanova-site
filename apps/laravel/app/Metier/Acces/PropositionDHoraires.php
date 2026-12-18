<?php

declare(strict_types=1);

namespace App\Metier\Acces;

use App\Metier\Annuaire\Accueil\Jour;

/** Une proposition d'horaires d'un site (`my_page_proposals`), sans auteur : seulement si elle est celle de la personne. */
final readonly class PropositionDHoraires
{
    public function __construct(
        public string $id,
        public string $statut,
        /** @var list<Horaire> */
        public array $depart,
        /** @var list<Horaire> */
        public array $propose,
        public Jour $envoyeeLe,
        public bool $mienne,
        /** La version lue (`row_version`) : un retrait ne vaut que pour elle. */
        public int $version,
    ) {}

    /** Ouverte : elle attend la relecture de NTanova ou une réponse de l'école, et bloque un nouvel envoi. */
    public function ouverte(): bool
    {
        return in_array($this->statut, ['envoyee', 'precision_demandee'], true);
    }

    /** L'auteur peut la retirer tant que NTanova ne l'a pas tranchée (`peutRetirer` d'Astro). */
    public function retirable(): bool
    {
        return $this->mienne && $this->ouverte();
    }

    /** Ce que l'école lit d'une proposition, avec les mots d'Astro (`libelleStatutProposition`). */
    public function libelleDuStatut(): string
    {
        return match ($this->statut) {
            'envoyee' => 'Chez NTanova · rien à faire',
            'precision_demandee' => 'À reprendre · NTanova a une question',
            'refusee' => 'Non retenue',
            'acceptee' => 'Acceptée · en attente de mise en ligne',
            'en_ligne' => 'Sur votre page',
            'retiree' => 'Retirée',
            'a_reverifier' => 'Chez NTanova · vérification en cours',
            'remplacee' => 'Remplacée par une version plus récente',
            default => $this->statut,
        };
    }
}
