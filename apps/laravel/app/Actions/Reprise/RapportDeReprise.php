<?php

namespace App\Actions\Reprise;

/**
 * Ce que la reprise a lu, repris et refusé. Des nombres et des identifiants, jamais une adresse ni un nom.
 */
class RapportDeReprise
{
    /** Au plus ce nombre d'identifiants par liste dans l'affichage, sauf demande contraire. */
    public const IDENTIFIANTS_AFFICHES = 25;

    /** @var array<string, int> */
    private array $nombres = [];

    /** @var array<string, list<string>> */
    private array $anomalies = [];

    public function compter(string $cle, int $n = 1): void
    {
        $this->nombres[$cle] = ($this->nombres[$cle] ?? 0) + $n;
    }

    public function nombre(string $cle): int
    {
        return $this->nombres[$cle] ?? 0;
    }

    /**
     * @return array<string, int>
     */
    public function nombres(): array
    {
        ksort($this->nombres);

        return $this->nombres;
    }

    /** @return array<string,array<string,int>> */
    public function bilan(): array
    {
        $bilan = [];
        foreach (['divisions', 'etablissements', 'sites', 'numeros', 'adresses', ...array_values(CatalogueLu::FAMILLES),
            ...array_values(LireVitrine::FAMILLES), 'fichiers', 'comptes', 'relais', 'admins', 'mandats', 'releves', 'messages'] as $famille) {
            $ligne = [];
            foreach (['lus', 'repris', 'deja_presents', 'a_part'] as $cle) {
                $ligne[$cle] = $this->nombre($famille.'.'.$cle);
            }
            $ligne['non_resolus'] = $ligne['lus'] - $ligne['repris'] - $ligne['deja_presents'] - $ligne['a_part'];
            $bilan[$famille] = $ligne;
        }

        return $bilan;
    }

    /** Signale un identifiant (compte, relais, mandat…) sous un libellé de motif. */
    public function signaler(string $motif, string $identifiant): void
    {
        $this->anomalies[$motif][] = $identifiant;
    }

    /**
     * @return array<string, list<string>>
     */
    public function anomalies(): array
    {
        ksort($this->anomalies);

        return $this->anomalies;
    }

    /**
     * Le rapport en lignes de texte.
     *
     * @return list<string>
     */
    public function lignes(bool $toutAfficher = false): array
    {
        $lignes = [];

        foreach ($this->groupes() as $titre => $cles) {
            $lignes[] = '';
            $lignes[] = $titre;

            foreach ($cles as $cle => $libelle) {
                $lignes[] = sprintf('  %-52s %d', $libelle, $this->nombre($cle));
            }
        }

        $lignes[] = '';
        $lignes[] = 'Famille | lus | repris | déjà présents | à part | non résolus';
        foreach ($this->bilan() as $famille => $ligne) {
            $lignes[] = $famille.' | '.implode(' | ', $ligne);
        }

        $lignes[] = '';
        $lignes[] = 'Inventaire complémentaire de la source, sans transfert ni réactivation';
        $indisponibles = [];
        foreach (InventorierLeSolde::SOURCES as $cle => [$table, $libelle]) {
            if ($this->nombre('indisponible.'.$cle)) {
                $indisponibles[$table] = true;

                continue;
            }
            $lignes[] = sprintf('  %-52s %d', $libelle, $this->nombre('inventaire.'.$cle));
            if ($cle === 'invitations') {
                $lignes[] = '    acceptées rapprochées : '.$this->nombre('invitations.rapprochees');
                $lignes[] = '    acceptées sans mandat repris : '.$this->nombre('invitations.sans_mandat');
            }
        }
        if ($indisponibles !== []) {
            $lignes[] = 'Non mesuré, tables absentes ou invisibles : '.implode(', ', array_keys($indisponibles)).'.';
        }

        $ignores = $this->ignoresParMotif();

        if ($ignores !== []) {
            $lignes[] = '';
            $lignes[] = 'Ignorés, par motif';

            foreach ($ignores as $cle => $n) {
                $lignes[] = sprintf('  %-52s %d', str_replace(['ignore.', '.'], ['', ' : '], $cle), $n);
            }
        }

        if ($this->anomalies !== []) {
            $lignes[] = '';
            $lignes[] = 'Anomalies (identifiants seulement)';

            foreach ($this->anomalies() as $motif => $ids) {
                $affiches = $toutAfficher ? $ids : array_slice($ids, 0, self::IDENTIFIANTS_AFFICHES);
                $reste = count($ids) - count($affiches);
                $lignes[] = sprintf('  %s (%d)', $motif, count($ids));

                foreach ($affiches as $id) {
                    $lignes[] = '    '.$id;
                }

                if ($reste > 0) {
                    $lignes[] = "    … et $reste autre(s), avec -v";
                }
            }
        }

        if (isset($this->anomalies['compte en attente de preuve de connexion'])) {
            $lignes[] = '';
            $lignes[] = 'Comptes en attente de preuve : régler la preuve dans la source avant --ecrire.';
            $lignes[] = 'Après écriture, --reprendre ne les ajoute pas : il faut repartir d’une cible vierge.';
        }

        return $lignes;
    }

    /**
     * Les compteurs « ignore.* » : le motif, puis le nombre.
     *
     * @return array<string, int>
     */
    private function ignoresParMotif(): array
    {
        return array_filter($this->nombres(), fn (int $n, string $cle): bool => str_starts_with($cle, 'ignore.'), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function groupes(): array
    {
        return [
            'Comptes' => [
                'comptes.lus' => 'lus dans la source',
                'comptes.google' => 'dont identité Google vérifiée',
                'comptes.repris' => 'repris',
                'comptes.deja_presents' => 'déjà présents dans la cible (laissés tels quels)',
                'comptes.non_confirmes' => 'repris sans adresse confirmée',
            ],
            'Rôles' => [
                'relais.lus' => 'relais lus',
                'roles.relais' => 'rôle « relais » attribué (relais actifs)',
                'relais.en_attente' => 'relais en attente : sans rôle',
                'relais.suspendus' => 'relais suspendus : sans rôle, suspension gardée',
                'relais.compte_non_repris' => 'relais dont le compte n’est pas repris',
                'admins.lus' => 'administrateurs lus',
                'roles.administrateur' => 'rôle « administrateur » attribué',
                'admins.compte_non_repris' => 'administrateurs dont le compte n’est pas repris',
            ],
            'Établissements et sites' => [
                'etablissements.repris' => 'établissements repris',
                'sites.repris' => 'sites repris',
                'sites.prets_en_brouillon' => '  dont prêts à la source, repris en brouillon',
            ],
            'Mandats' => [
                'mandats.lus' => 'lus dans la source',
                'mandats.responsable' => 'responsable → responsable de page, sans direction',
                'mandats.tient_la_page' => 'tient la page → gestionnaire de page',
                'mandats.telephone' => 'mandats avec autorisation du téléphone',
                'mandats.frais_non_repris' => 'droit sur les frais à la source, non repris',
                'mandats.repris' => 'repris',
                'mandats.actif' => '  dont actifs',
                'mandats.suspendu' => '  dont suspendus',
                'mandats.retire' => '  dont retirés',
                'mandats.deja_presents' => 'déjà présents dans la cible (laissés tels quels)',
            ],
        ];
    }
}
