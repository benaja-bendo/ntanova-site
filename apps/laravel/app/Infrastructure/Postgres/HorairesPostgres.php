<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use App\Metier\Acces\EnvoiDHoraires;
use App\Metier\Acces\Horaire;
use App\Metier\Acces\HorairesDUnSite;
use App\Metier\Acces\HorairesProposes;
use App\Metier\Acces\Identite;
use App\Metier\Acces\IssueDeLaReponse;
use App\Metier\Acces\MessageDuDialogue;
use App\Metier\Acces\PropositionDHoraires;
use App\Metier\Acces\ReponseAuRetrait;
use App\Metier\Acces\ReponseAuxHoraires;
use App\Metier\Acces\ReponseDeLEcole;
use App\Metier\Acces\RetraitDHoraires;
use App\Metier\Acces\SessionFermee;
use App\Metier\Acces\SiteProposable;
use App\Metier\Annuaire\Accueil\Jour;

/**
 * Les horaires sur la copie autonome : cinq fonctions du schéma `identite`, limitées à la rubrique horaires, retrouvent
 * le compte dans la session vivante, puis appellent les fonctions existantes (mandat, base, verrous et journal compris).
 */
final readonly class HorairesPostgres implements HorairesProposes
{
    public function __construct(private BaseComptes $base) {}

    public function sites(Identite $identite): array
    {
        $lignes = $this->json('select identite.sites_horaires(?) as r', [self::session($identite)]);
        if ($lignes === null) {
            throw new SessionFermee;
        }

        return array_values(array_map(fn (array $s) => new SiteProposable(
            site: self::texte($s['site'] ?? null),
            ecole: self::texte($s['ecole'] ?? null),
            nom: self::texte($s['nom'] ?? null),
            publie: ($s['publie'] ?? false) === true,
        ), array_filter($lignes, is_array(...))));
    }

    public function duSite(Identite $identite, string $site): ?HorairesDUnSite
    {
        $page = $this->json('select identite.horaires_du_site(?,?::uuid) as r', [self::session($identite), $site]) ?? [];
        if (($page['etat'] ?? null) === 'session') {
            throw new SessionFermee;
        }
        if (($page['etat'] ?? null) !== 'ok' || ! is_array($page['base'] ?? null)) {
            return null;
        }
        $jour = fn (mixed $v): ?Jour => is_string($v) ? new Jour($v) : null;
        /** @var array<string, mixed> $base */
        $base = $page['base'];

        return new HorairesDUnSite(
            site: self::texte($page['site'] ?? null),
            ecole: self::texte($page['ecole'] ?? null),
            nom: self::texte($page['nom'] ?? null),
            publie: ($page['publie'] ?? false) === true,
            horaires: Horaire::dansLOrdre($page['horaires'] ?? []),
            source: is_string($page['source'] ?? null) ? $page['source'] : null,
            ditLe: $jour($page['dit_le'] ?? null),
            base: $base,
            entreesOuvertes: ($page['entrees_ouvertes'] ?? false) === true,
            propositions: array_values(array_map(fn (array $p) => new PropositionDHoraires(
                id: self::texte($p['id'] ?? null),
                statut: self::texte($p['statut'] ?? null),
                depart: Horaire::dansLOrdre($p['depart'] ?? []),
                propose: Horaire::dansLOrdre($p['propose'] ?? []),
                envoyeeLe: new Jour(self::texte($p['envoyee_le'] ?? null)),
                mienne: ($p['mienne'] ?? false) === true,
                version: is_int($p['version'] ?? null) ? $p['version'] : 0,
                echanges: array_values(array_map(fn (array $m) => new MessageDuDialogue(
                    auteur: self::texte($m['auteur'] ?? null),
                    genre: self::texte($m['genre'] ?? null),
                    texte: self::texte($m['texte'] ?? null),
                    le: new Jour(self::texte($m['le'] ?? null)),
                    heure: self::texte($m['heure'] ?? null),
                ), array_filter(is_array($p['echanges'] ?? null) ? $p['echanges'] : [], is_array(...)))),
                motif: is_string($p['motif'] ?? null) ? $p['motif'] : null,
            ), array_filter(is_array($page['propositions'] ?? null) ? $page['propositions'] : [], is_array(...)))),
        );
    }

    public function proposer(Identite $identite, EnvoiDHoraires $envoi): ReponseAuxHoraires
    {
        $horaires = '{'.implode(',', array_map(fn (Horaire $h) => $h->value, $envoi->horaires)).'}';
        $reponse = $this->json('select identite.proposer_horaires(?,?::uuid,?::uuid,?::jsonb,?::text[]) as r', [
            self::session($identite), $envoi->envoi, $envoi->site, json_encode($envoi->base, JSON_THROW_ON_ERROR), $horaires,
        ]) ?? [];

        return ReponseAuxHoraires::tryFrom(self::texte($reponse['etat'] ?? null)) ?? ReponseAuxHoraires::SessionFermee;
    }

    public function retirer(Identite $identite, RetraitDHoraires $retrait): ReponseAuRetrait
    {
        $reponse = $this->json('select identite.retirer_horaires(?,?::uuid,?::uuid,?::integer) as r', [
            self::session($identite), $retrait->site, $retrait->proposition, (string) $retrait->version,
        ]) ?? [];

        return ReponseAuRetrait::tryFrom(self::texte($reponse['etat'] ?? null)) ?? ReponseAuRetrait::SessionFermee;
    }

    public function repondre(Identite $identite, ReponseDeLEcole $reponse): IssueDeLaReponse
    {
        $issue = $this->json('select identite.repondre_horaires(?,?::uuid,?::uuid,?::integer,?::uuid,?) as r', [
            self::session($identite), $reponse->site, $reponse->proposition, (string) $reponse->version, $reponse->reponse, $reponse->texte,
        ]) ?? [];
        $etat = self::texte($issue['etat'] ?? null);
        // Une réponse déjà reçue alors qu'une nouvelle question attend : ne jamais la dire résolue.
        if ($etat === 'rejouee' && ($issue['statut'] ?? null) === 'precision_demandee') {
            return IssueDeLaReponse::RejoueeNouvelleQuestion;
        }

        return IssueDeLaReponse::tryFrom($etat) ?? IssueDeLaReponse::SessionFermee;
    }

    /**
     * @param  list<string>  $valeurs
     * @return array<mixed>|null
     */
    private function json(string $sql, array $valeurs): ?array
    {
        $json = $this->base->ligne($sql, $valeurs)['r'] ?? null;
        if (! is_string($json)) {
            return null;
        }
        $donnees = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return is_array($donnees) ? $donnees : null;
    }

    private static function texte(mixed $valeur): string
    {
        return is_string($valeur) ? $valeur : '';
    }

    private static function session(Identite $identite): string
    {
        return hash('sha256', $identite->jeton->valeur());
    }
}
