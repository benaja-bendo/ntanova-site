<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use App\Models\SchoolReport;
use App\Models\SchoolReportContact;
use App\Models\SchoolReportPhoto;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class LireAttentes
{
    /**
     * L'identifiant du téléphone lie le témoin historique et l'unique dossier de relecture.
     * Une décision antérieure n'est jamais transformée en demande à traiter.
     *
     * @param  list<array<string,mixed>>  $releves
     * @param  array<string,true>  $actifs
     * @return array<string,list<array<string,mixed>>>
     */
    public function handle(Connection $source, array $releves, array $actifs, CopierImages $copies, RapportDeReprise $rapport): array
    {
        if ($source->scalar("select exists(select from prive.alertes_de_publication(array(select id from public.campuses where publication = 'prete')))")) {
            throw new RepriseImpossible('Refus ou mot de la direction sur un relevé accepté. Préserver l’alerte de publication avant reprise.');
        }
        $alertesHistoriques = (int) $source->scalar("select count(*) from prive.alertes_de_publication(array(select id from public.campuses where publication <> 'prete'))");
        if ($alertesHistoriques > 0) {
            $rapport->compter('attentes.alertes_historiques', $alertesHistoriques);
        }
        $attentes = $this->dossiers($releves, $actifs);
        $enAttente = $source->table('public.field_submissions')->where('status', 'a_valider');
        if (count($attentes) !== (clone $enAttente)->count()
            || (clone $enAttente)->join('auth.users as u', 'u.id', '=', 'relay_id')->whereNull('u.email_confirmed_at')->exists()
            || (clone $enAttente)->join('public.submission_reviews as r', 'r.submission_id', '=', 'field_submissions.id')->exists()) {
            throw new RepriseImpossible('Une attente est sans auteur vérifié ou comporte déjà une révision.');
        }
        $ids = $enAttente->select('id');
        $photos = $this->photos($source, $ids, $attentes, $copies, $rapport);
        $contacts = $nombres = [];
        $personnes = $source->table('prive.direction_contacts')->whereIn('submission_id', $ids)
            ->select('id', 'submission_id', 'campus_id', 'source', 'kind', 'role', 'role_detail', 'name', 'whatsapp',
                'contact_agreement', 'agreement_at', 'said_note', 'received_at', 'corrected_at');
        foreach ($personnes->lazyById(AnalyserLaSource::LOT) as $contact) {
            $id = $contact->submission_id;
            $nombres[$id] = ($nombres[$id] ?? 0) + 1;
            $contacts[] = $this->contact($contact, $attentes[$id]['evidence']['direction'], $nombres[$id]);
        }

        return ['school_reports' => array_values($attentes), 'school_report_photos' => $photos, 'school_report_contacts' => $contacts];
    }

    /**
     * @param  list<array<string,mixed>>  $releves
     * @param  array<string,true>  $actifs
     * @return array<string,array<string,mixed>>
     */
    private function dossiers(array $releves, array $actifs): array
    {
        $attentes = [];
        foreach ($releves as $ligne) {
            if ($ligne['status'] !== 'a_valider') {
                continue;
            }
            $donnees = json_decode($ligne['payload'], true, flags: JSON_THROW_ON_ERROR);
            $id = $ligne['id'];
            if (! isset($actifs[$ligne['relay_id']]) || $ligne['campus_id'] !== null
                || $donnees['kind'] !== 'releve' || ! isset(SchoolReport::TYPES[$donnees['school_kind']])
                || ! is_array($donnees['levels']) || ! array_is_list($donnees['levels'])
                || ! in_array($donnees['direction_seen'] ?? null, [null, 'vue', 'absente', 'refus'], true)
                || array_filter(['decided_at', 'message_to_relay', 'corrects_submission_id', 'accepted_as', 'reason', 'trial_validated_at'],
                    fn (string $champ): bool => isset($donnees[$champ]))) {
                throw new RepriseImpossible('Attente hors périmètre. Vérifier le relais, la décision, les corrections et les visites.');
            }
            $date = CompteSupabase::horodatage($ligne['received_at']);
            $attentes[$id] = [
                'id' => $id, 'request_id' => $id, 'author_id' => $ligne['relay_id'], 'origin' => 'relais',
                'status' => 'soumis', 'revision' => 1, 'campus_id' => null, 'city' => null, 'district' => null,
                'school_name' => $ligne['sign_name'], 'kind' => $donnees['school_kind'],
                'created_at' => $date, 'updated_at' => $date, 'dialogue' => [],
                'evidence' => [
                    'id' => $id, 'type' => $donnees['kind'], 'nomEnseigne' => $ligne['sign_name'],
                    'typeEcole' => $donnees['school_kind'], 'niveaux' => $donnees['levels'],
                    'prisLe' => Carbon::parse($ligne['taken_at'])->utc()->toISOString(),
                    'precisionM' => $ligne['accuracy_m'], 'position' => $ligne['longitude'] === null ? null
                        : ['latitude' => $ligne['latitude'], 'longitude' => $ligne['longitude']],
                    'direction' => $donnees['direction_seen'] ?? null, 'repere' => $donnees['landmark'] ?? null,
                    'programme' => $donnees['curriculum_note'] ?? null, 'numeroEnseigne' => $donnees['sign_phone'] ?? null,
                    'programmesVus' => $donnees['observed_programs'] ?? null, 'formationsVues' => $donnees['observed_formations'] ?? [],
                    'programmesEnPhoto' => $donnees['programs_photographed'] ?? false, 'repasser' => $donnees['come_back_note'] ?? null,
                    'sigle' => $donnees['acronym'] ?? null, 'remarque' => $donnees['relay_note'] ?? null,
                    'vusSurPlace' => $donnees['seen_equipment'] ?? [], 'cloture' => $donnees['fence'] ?? null,
                    'doublonDe' => $donnees['duplicate_of_campus_id'] ?? null, 'autreSiteDe' => $donnees['duplicate_of_institution_id'] ?? null,
                ],
            ];
        }

        return $attentes;
    }

    /**
     * @param  array<string,array<string,mixed>>  $attentes
     * @return list<array<string,mixed>>
     */
    private function photos(Connection $source, Builder $ids, array $attentes, CopierImages $copies, RapportDeReprise $rapport): array
    {
        $photos = $nombres = $enseignes = [];
        $pieces = $source->table('public.field_submission_photos as p')->whereIn('submission_id', $ids)
            ->select('p.id', 'p.submission_id', 'p.role', 'p.storage_path', 'p.is_public', 'p.mime', 'p.bytes',
                'p.width', 'p.height', 'p.taken_at', 'p.received_at')->selectRaw('to_json(p.shows) as sujets, exists(
                select from public.public_campus_media m where m.storage_path = p.storage_path or m.id = p.id
                union all select from prive.media_cleanup_queue q where q.storage_path = p.storage_path
                union all select from public.public_campus_photos f where f.storage_path = p.storage_path or f.id = p.id
            ) as exposee');
        foreach ($pieces->lazyById(AnalyserLaSource::LOT, 'p.id', 'id') as $piece) {
            $id = $piece->submission_id;
            $nombres[$id] = ($nombres[$id] ?? 0) + 1;
            $sujets = json_decode($piece->sujets ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            if ($piece->is_public !== false || $piece->exposee || ! isset($attentes[$id], SchoolReportPhoto::ROLES[$piece->role])
                || ! Str::isUuid($piece->id) || ! Str::isUuid($id) || ! $piece->taken_at || ! $piece->received_at
                || $nombres[$id] > 20 || ($piece->role === 'signboard' && isset($enseignes[$id]))
                || ! is_array($sujets) || ! array_is_list($sujets) || count($sujets) > 3
                || array_filter($sujets, fn ($sujet): bool => ! in_array($sujet, ['signboard', 'entrance', 'building'], true))
                || count(array_unique($sujets)) !== count($sujets)) {
                throw new RepriseImpossible('Preuve privée incohérente ou déjà exposée. Vérifier les droits et les pièces.');
            }
            if ($piece->role === 'signboard') {
                $enseignes[$id] = true;
            }
            $date = CompteSupabase::horodatage($piece->received_at);
            $photos[] = [
                'id' => $piece->id, 'school_report_id' => $id, 'role' => $piece->role, 'size' => $piece->bytes,
                'width' => $piece->width, 'height' => $piece->height, 'mime' => $piece->mime,
                'subjects' => json_encode($sujets, JSON_THROW_ON_ERROR), 'taken_at' => Carbon::parse($piece->taken_at)->utc()->toISOString(),
                'created_at' => $date, 'updated_at' => $date, ...$copies->original($piece),
            ];
        }
        $rapport->compter('attentes.sans_photo', count($attentes) - count($nombres));
        $rapport->compter('attentes.sans_enseigne', count($attentes) - count($enseignes));

        return $photos;
    }

    /** @return array<string,mixed> */
    private function contact(object $contact, ?string $direction, int $rang): array
    {
        $refus = $direction === 'refus' && $contact->contact_agreement === false && filled($contact->said_note)
            && $contact->name === null && $contact->role === null && $contact->role_detail === null;
        $personne = in_array($direction, ['vue', 'absente'], true) && isset(SchoolReportContact::FONCTIONS[$contact->role]);
        if ((! $refus && ! $personne) || $rang > 3 || $contact->source !== 'relais' || $contact->kind !== 'personne'
            || $contact->campus_id !== null || $contact->corrected_at !== null || ! $contact->received_at
            || $contact->contact_agreement !== ($contact->agreement_at !== null)
            || ($contact->whatsapp !== null && (! $contact->contact_agreement || ! preg_match('/^[1-9][0-9]{7,14}$/D', $contact->whatsapp)))
            || mb_strlen($contact->name ?? '') > 160 || mb_strlen($contact->role_detail ?? '') > 100 || mb_strlen($contact->said_note ?? '') > 1000) {
            throw new RepriseImpossible('Contact privé à rapprocher. Vérifier le refus, la provenance et l’accord daté.');
        }
        $date = CompteSupabase::horodatage($contact->received_at);

        return ['id' => $contact->id, 'school_report_id' => $contact->submission_id, 'created_at' => $date, 'updated_at' => $date,
            'details' => [
                'releveId' => $contact->submission_id, 'contactId' => $contact->id,
                'fonction' => $contact->role, 'precisionFonction' => $contact->role_detail, 'nom' => $contact->name,
                'accord' => $contact->contact_agreement, 'whatsapp' => $contact->whatsapp,
                'accordLe' => $contact->agreement_at, 'note' => $contact->said_note,
            ]];
    }
}
