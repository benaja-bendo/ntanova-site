<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use App\Models\PublicRequest;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;

/**
 * La boîte de réception reste privée, y compris au rejeu. Les anciens laissez-passer et
 * baux d'envoi ne sortent pas de la source. Une alerte historique ne repart pas seule.
 */
final class LireMessages
{
    /** Noms de la couche historique src/infra/supabase/champs-demandes.ts. */
    private const CHAMPS = [
        'origin' => 'origine', 'subject' => 'sujet', 'contact_context' => 'contexte', 'school_name' => 'nomEcole',
        'town' => 'ville', 'landmark' => 'repere', 'other_details' => 'autreChose', 'levels' => 'niveaux',
        'is_from_school' => 'deLEcole', 'campus_id' => 'fiche', 'topic' => 'information', 'knowledge' => 'source',
        'removal' => 'aRetirer', 'removal_details' => 'precision', 'reply' => 'reponse', 'contact' => 'coordonnee',
        'person_name' => 'nomPersonne',
    ];

    /**
     * @param  array<string,array<string,mixed>>  $sites
     * @return list<array<string,mixed>>
     */
    public function handle(Connection $source, RapportDeReprise $rapport, array $sites): array
    {
        $messages = [];
        $lignes = $source->table('prive.public_requests as m')
            ->leftJoin('prive.public_requests as suite', 'suite.id', '=', 'm.follows_id')
            ->leftJoin('prive.public_requests as origine', 'origine.id', '=', 'm.redirected_from_id')
            ->leftJoin('prive.public_request_removals as retrait', 'retrait.request_id', '=', 'm.id')
            ->leftJoin('prive.public_request_notices as avis', 'avis.request_id', '=', 'm.id')
            ->select(['m.id', 'm.reference', 'm.kind', 'm.state', 'm.campus_id', 'm.current_revision', 'm.row_version',
                'm.decision', 'm.decision_note', 'm.decided_at', 'm.received_at', 'm.opened_at', 'm.closed_at', 'm.spam_since',
                'm.reply_channel', 'm.reply_state', 'm.replied_on', 'm.limit_reached_at', 'suite.reference as follows',
                'origine.reference as redirected_from', 'avis.state as notice_state', 'avis.sent_at',
                'avis.attempts', 'avis.last_error'])
            ->selectRaw(<<<'SQL'
                (to_jsonb(retrait) - 'request_id') as removal,
                (select jsonb_object_agg(v.revision, jsonb_build_object(
                    'content', v.content,'late', v.late,'received_at',v.received_at))
                    from prive.public_request_versions v where v.request_id = m.id) as versions,
                (select jsonb_agg(jsonb_build_object(
                    'at',e.at,'what',e.what,'detail',e.detail,'by_user',e.by_user) order by e.id)
                    from prive.public_request_events e where e.request_id = m.id) as events
                SQL);
        foreach ($lignes->lazyById(AnalyserLaSource::LOT, 'm.id', 'id') as $ligne) {
            $rapport->compter('messages.lus');
            $versions = json_decode($ligne->versions ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $retrait = json_decode($ligne->removal ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            if (! isset($versions[$ligne->current_revision]) || ($ligne->kind === 'retrait' && ! is_array($retrait))
                || ($ligne->campus_id && ! isset($sites[$ligne->campus_id]))
                || (isset($retrait['target_campus_id']) && ! isset($sites[$retrait['target_campus_id']]))) {
                throw new RepriseImpossible('Message incomplet ou cible de retrait inconnue. Vérifier la copie avant toute reprise.');
            }
            foreach ($versions as $revision => $version) {
                $contenu = [];
                foreach ($version['content'] as $champ => $valeur) {
                    $contenu[self::CHAMPS[$champ] ?? $champ] = $valeur;
                }
                $versions[$revision]['content'] = $contenu;
            }
            $messages[] = [
                'id' => $ligne->reference, 'state' => $ligne->state, 'kind' => $ligne->kind, 'campus_id' => $ligne->campus_id,
                'current_revision' => $ligne->current_revision, 'row_version' => $ligne->row_version,
                'reply_channel' => $ligne->reply_channel, 'reply_state' => $ligne->reply_state,
                'replied_on' => $ligne->replied_on, 'decision' => $ligne->decision,
                'received_at' => CompteSupabase::horodatage($ligne->received_at),
                'opened_at' => CompteSupabase::horodatage($ligne->opened_at),
                'closed_at' => CompteSupabase::horodatage($ligne->closed_at),
                'spam_since' => CompteSupabase::horodatage($ligne->spam_since),
                'notice_attempts' => $ligne->attempts ?? 0,
                'notified_at' => CompteSupabase::horodatage($ligne->sent_at),
                'notice_due_at' => null, 'key_hash' => null,
                'versions' => $versions,
                'handling' => [
                    'decision_note' => $ligne->decision_note, 'decided_at' => $ligne->decided_at,
                    'events' => json_decode($ligne->events ?? '[]', true, flags: JSON_THROW_ON_ERROR),
                    'removal' => $retrait, 'follows' => $ligne->follows, 'redirected_from' => $ligne->redirected_from,
                    'limit_reached_at' => $ligne->limit_reached_at,
                    'old_notice' => $ligne->notice_state, 'old_error' => $ligne->last_error,
                ],
            ];
        }

        return $messages;
    }

    /**
     * Les données du plan restent stables pour son empreinte. Seule l'écriture chiffre les colonnes.
     *
     * @param  array<string,mixed>  $ligne
     * @return array<string,mixed>
     */
    public static function destination(array $ligne): array
    {
        return (new PublicRequest)->forceFill($ligne)->getAttributes();
    }

    /** @param array<string,mixed> $ligne */
    public static function verifier(array $ligne, object $enregistrement): bool
    {
        $message = (new PublicRequest)->newFromBuilder((array) $enregistrement);
        try {
            foreach ($ligne as $cle => $attendu) {
                $lu = match ($cle) {
                    'versions','handling' => $message->getAttribute($cle),
                    'replied_on' => $message->replied_on?->toDateString(),
                    default => $message->getRawOriginal($cle),
                };
                if ($lu !== $attendu) {
                    return false;
                }
            }
        } catch (DecryptException) {
            return false;
        }

        return true;
    }
}
