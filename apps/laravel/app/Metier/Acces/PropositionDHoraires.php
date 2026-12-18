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
        /** La version lue (`row_version`) : un retrait ou une réponse ne vaut que pour elle. */
        public int $version,
        /** @var list<MessageDuDialogue> Les échanges avec NTanova, dans l'ordre. */
        public array $echanges = [],
        /** La phrase servie avec un refus (`status_reason`), jamais pour une question : elle répéterait les échanges. */
        public ?string $motif = null,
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

    /**
     * NTanova attend une réponse de l'école (`peutRepondre` d'Astro). Pas seulement l'auteur : toute personne au mandat
     * actif pour proposer sur ce site répond au nom de l'école ; le retrait, lui, reste à l'auteur.
     */
    public function attendUneReponse(): bool
    {
        return $this->statut === 'precision_demandee';
    }

    /** Où en est l'échange, avec les mots d'Astro (`suiviDeLaCorrection`) ; null : rien de plus que l'état. */
    public function suiviDeLEchange(): ?string
    {
        $dernier = $this->echanges === [] ? null : $this->echanges[count($this->echanges) - 1];

        return match (true) {
            $this->attendUneReponse() => 'NTanova a une question sur cette proposition. Répondez-lui ci-dessous, au nom de l’école.',
            in_array($this->statut, ['envoyee', 'a_reverifier'], true) && $dernier?->auteur === 'ecole' => 'Votre réponse est partie. NTanova relit la proposition.',
            default => null,
        };
    }

    /**
     * La phrase que NTanova a écrite pour l'école en refusant (`phraseDuRefus` d'Astro) : le dernier refus des échanges,
     * sinon le motif servi avec la proposition refusée. Rien pour une autre décision.
     */
    public function phraseDuRefus(): ?string
    {
        if ($this->statut !== 'refusee') {
            return null;
        }
        $refus = array_values(array_filter($this->echanges, fn (MessageDuDialogue $m) => $m->genre === 'refus'));

        return $refus === [] ? $this->motif : $refus[count($refus) - 1]->texte;
    }

    /** @return list<MessageDuDialogue> Les questions et les réponses, sans le refus (dit à part par `phraseDuRefus`). */
    public function questionsEtReponses(): array
    {
        return array_values(array_filter($this->echanges, fn (MessageDuDialogue $m) => $m->genre !== 'refus'));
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
