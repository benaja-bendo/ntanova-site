<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use Illuminate\Database\Connection;

/**
 * Les vues servies ne disent rien des demandes encore à traiter ni des fichiers privés.
 * Inventorier ces volumes à part, sans transférer un jeton, un destinataire ou une pièce.
 */
final class InventorierLeSolde
{
    /** La liste est fixe. Un libellé et un filtre par compteur, jamais d'expression fournie par l'opérateur. */
    public const SOURCES = [
        'invitations' => ['prive.school_invitations', 'Invitations historiques', 'true'],
        'invitations_attente' => ['prive.school_invitations', 'dont invitations en attente', "status = 'en_attente'"],
        'courriers' => ['prive.school_invitation_mails', 'Courriels en attente ou en cours', "state in ('a_envoyer','en_cours')"],
        'facteurs' => ['auth.mfa_factors', 'Facteurs de connexion historiques', 'true'],
        'representations' => ['prive.school_takeovers', 'Demandes de représentation', 'true'],
        'propositions' => ['prive.page_proposals', 'Corrections de fiches hors historique Laravel', 'true'],
        'propositions_ouvertes' => ['prive.page_proposals', 'dont corrections à traiter ou vérifier', "status in ('envoyee','precision_demandee','acceptee','a_reverifier')"],
        'contacts' => ['prive.direction_contacts', 'Contacts privés des directions', 'true'],
        'demandes' => ['public.campus_requests', 'Demandes de complément ouvertes', "state = 'ouverte'"],
        'familles' => ['public.family_demands', 'Demandes anonymes des familles', 'true'],
        'missions' => ['public.missions', 'Missions des relais', 'true'],
        'missions_ouvertes' => ['public.missions', 'dont missions ouvertes', "status = 'open'"],
        'relectures' => ['public.submission_reviews', 'Relectures de relevés', 'true'],
        'identites' => ['prive.relay_identity', 'Identités privées des relais', 'true'],
        'paiements' => ['prive.relay_payment_details', 'Coordonnées de paiement des relais', 'true'],
        'lots_paie' => ['public.payout_batches', 'Lots de paiement', 'true'],
        'virements' => ['public.payout_transfers', 'Transferts de paiement', 'true'],
        'photos_releves' => ['public.field_submission_photos', 'Originaux des relevés, tous statuts', 'true'],
        'medias_prives' => ['public.campus_media', 'Médias sans publication', 'not is_public'],
        'fichiers_source' => ['storage.objects', 'Objets enregistrés dans le bucket releves', "bucket_id = 'releves'"],
        'nettoyage' => ['prive.media_cleanup_queue', 'File de suppression des médias', 'true'],
    ];

    /** @param  list<array<string,mixed>>  $mandats */
    public function handle(Connection $source, RapportDeReprise $rapport, array $mandats): void
    {
        $tables = $source->table('information_schema.tables')
            ->whereIn('table_schema', ['auth', 'prive', 'public', 'storage'])
            ->selectRaw("table_schema || '.' || table_name as relation")->pluck('relation')->flip();
        $inventaire = $source->query();
        $presentes = [];
        foreach (self::SOURCES as $cle => [$table, , $filtre]) {
            if (! $tables->has($table)) {
                $rapport->compter('indisponible.'.$cle);

                continue;
            }

            $presentes[] = $cle;
            $inventaire->selectSub($source->table($table)->selectRaw('count(*)')->whereRaw($filtre), $cle);
        }
        if ($presentes !== []) {
            foreach ((array) $inventaire->first() as $cle => $nombre) {
                $rapport->compter('inventaire.'.$cle, $nombre);
            }
        }

        if ($tables->has('prive.school_invitations')) {
            $this->verifierInvitations($source, $rapport, $mandats);
        }
    }

    /**
     * Le droit vient du mandat actuel. L'invitation ne le rouvre jamais et ne remplace jamais ses délégations.
     *
     * @param  list<array<string,mixed>>  $mandats
     */
    private function verifierInvitations(Connection $source, RapportDeReprise $rapport, array $mandats): void
    {
        $parId = array_column($mandats, null, 'id');
        $acceptees = $source->table('prive.school_invitations')->where('status', 'acceptee')
            ->select('id', 'membership_id', 'accepted_by', 'institution_id', 'campus_id', 'role');

        foreach ($acceptees->lazyById(AnalyserLaSource::LOT) as $invitation) {
            $mandat = $parId[$invitation->membership_id] ?? null;
            if ($mandat === null) {
                $rapport->compter('invitations.sans_mandat');
                $rapport->signaler('invitation acceptée sans mandat repris', $invitation->id);

                continue;
            }
            $role = AnalyserLaSource::ROLES_ECOLE[$invitation->role] ?? null;
            if ($mandat['user_id'] !== $invitation->accepted_by || $mandat['institution_id'] !== $invitation->institution_id
                || $mandat['campus_id'] !== $invitation->campus_id || $mandat['role'] !== $role?->value) {
                throw new RepriseImpossible('Le titulaire, le rôle ou le périmètre d’une invitation acceptée contredit le mandat. Vérifier les droits avant reprise.');
            }
            $rapport->compter('invitations.rapprochees');
        }
    }
}
