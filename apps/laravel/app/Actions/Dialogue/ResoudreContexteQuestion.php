<?php

namespace App\Actions\Dialogue;

use App\Actions\Pages\OffresPubliques;
use App\Actions\Pages\RenseignementsPublics;
use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\PublicationAgreement;
use App\Models\SchoolEnquiry;
use App\Support\Enseignement;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Résout et vérifie côté serveur le contexte facultatif d'une question (site seul, classe,
 * formation ou formation + groupe) et contrôle la cohérence lors du retour vers la page publique.
 */
final class ResoudreContexteQuestion
{
    public function __construct(private OffresPubliques $offres) {}

    /**
     * @return array{
     *   kind: string,
     *   program: CampusProgram|null,
     *   program_id: string|null,
     *   program_public_code: string|null,
     *   group_code: string|null,
     *   class_code: string|null,
     *   label: string|null,
     *   detail: string|null,
     *   snapshot: array<string,mixed>|null,
     *   sujet_defaut: string,
     *   retour_query: array<string,string>
     * }
     */
    public function resoudre(
        Campus $site,
        mixed $formationParam,
        mixed $groupeParam,
        mixed $classeParam,
        int $statutEchec = 404,
    ): array {
        $formation = is_string($formationParam) ? trim($formationParam) : '';
        $groupe = is_string($groupeParam) ? trim($groupeParam) : '';
        $classe = is_string($classeParam) ? trim($classeParam) : '';

        if ($formation === '' && $groupe === '' && $classe === '') {
            return $this->siteSeul();
        }

        // Un groupe sans formation ou une classe cumulée avec une formation sont incohérents : refus explicite sans repli silencieux.
        if (($groupe !== '' && $formation === '') || ($classe !== '' && $formation !== '')) {
            abort($statutEchec);
        }

        $site->loadMissing(['cycles' => fn ($q) => $q->actifs(), 'programs' => fn ($q) => $q->actifs(), 'fees' => fn ($q) => $q->actifs()]);

        if ($formation !== '') {
            $programme = Str::isUuid($formation)
                ? $site->programs->firstWhere('id', $formation)
                : $site->programs->firstWhere('public_code', $formation);

            if (! $programme) {
                abort($statutEchec);
            }

            if ($groupe !== '') {
                $session = $this->sessionActive($programme, $groupe);
                if (! $session) {
                    abort($statutEchec);
                }

                $nomGroupe = (string) ($session['title'] ?? $session['label'] ?? $session['name'] ?? $groupe);
                $horaire = self::resumeSession($session);
                $libelle = mb_substr($programme->title.' · '.$nomGroupe, 0, 160);

                return [
                    'kind' => 'groupe',
                    'program' => $programme,
                    'program_id' => $programme->id,
                    'program_public_code' => $programme->public_code,
                    'group_code' => $groupe,
                    'class_code' => null,
                    'label' => $libelle,
                    'detail' => $horaire,
                    'snapshot' => [
                        'formation' => $programme->title,
                        'groupe' => $nomGroupe,
                        'horaire' => $horaire,
                        'statut' => ! empty($session['full']) ? 'complet' : (string) ($session['status'] ?? ''),
                        'ends_on' => $session['ends_on'] ?? null,
                    ],
                    'sujet_defaut' => 'formation',
                    'retour_query' => ['formation' => $programme->public_code, 'groupe' => $groupe],
                ];
            }

            return [
                'kind' => 'formation',
                'program' => $programme,
                'program_id' => $programme->id,
                'program_public_code' => $programme->public_code,
                'group_code' => null,
                'class_code' => null,
                'label' => mb_substr($programme->title, 0, 160),
                'detail' => null,
                'snapshot' => ['formation' => $programme->title],
                'sujet_defaut' => 'formation',
                'retour_query' => ['formation' => $programme->public_code],
            ];
        }

        // Sélection par classe ou cycle
        $classesAccord = $this->classesAccord($site);
        $etatOffres = $this->offres->handle($site, ['classe' => $classe], $classesAccord);
        if ($etatOffres['indisponible'] || blank($etatOffres['classe'] ?? null)) {
            abort($statutEchec);
        }

        $nomClasse = (string) $etatOffres['classe'];

        return [
            'kind' => 'classe',
            'program' => null,
            'program_id' => null,
            'program_public_code' => null,
            'group_code' => null,
            'class_code' => $classe,
            'label' => mb_substr($nomClasse, 0, 160),
            'detail' => null,
            'snapshot' => ['classe' => $nomClasse],
            'sujet_defaut' => 'inscription',
            'retour_query' => ['classe' => $classe],
        ];
    }

    /**
     * Vérifie lors de l'ouverture d'un fil si le contexte d'origine est toujours disponible
     * et identique sur la page publique actuelle.
     *
     * @return array{url:?string,libelle_lien:string,alerte:?string,disponible:bool}
     */
    public function verifierRetour(SchoolEnquiry $message): array
    {
        $site = $message->campus;
        if (! $site || $site->trashed() || $site->publication !== Publication::Publiee || ! $site->public_number) {
            return [
                'url' => null,
                'libelle_lien' => 'Page de l’établissement',
                'alerte' => 'Cette page n’est plus publiée actuellement.',
                'disponible' => false,
            ];
        }

        $baseUrl = self::adresse($site, []);
        $kind = $message->context_kind ?? ($message->program_id ? 'formation' : 'site');

        if ($kind === 'site') {
            return [
                'url' => $baseUrl,
                'libelle_lien' => 'Voir la page actuelle de l’établissement',
                'alerte' => null,
                'disponible' => true,
            ];
        }

        $site->loadMissing(['cycles' => fn ($q) => $q->actifs(), 'programs' => fn ($q) => $q->actifs(), 'fees' => fn ($q) => $q->actifs()]);

        if ($kind === 'groupe' || $kind === 'formation') {
            $programme = $message->program_public_code
                ? $site->programs->firstWhere('public_code', $message->program_public_code)
                : ($message->program_id ? $site->programs->firstWhere('id', $message->program_id) : null);

            if (! $programme) {
                return [
                    'url' => $baseUrl,
                    'libelle_lien' => 'Voir la page actuelle de l’établissement',
                    'alerte' => 'La formation concernée n’est plus affichée sur la page actuelle.',
                    'disponible' => false,
                ];
            }

            if ($kind === 'groupe' && $message->group_code) {
                $session = $this->sessionActive($programme, $message->group_code);
                if (! $session) {
                    return [
                        'url' => self::adresse($site, ['formation' => $programme->public_code]),
                        'libelle_lien' => 'Voir la formation actuelle',
                        'alerte' => 'Le groupe concerné n’est plus affiché sur la page actuelle.',
                        'disponible' => false,
                    ];
                }

                $snap = $message->context_snapshot ?? [];
                $horaireActuel = self::resumeSession($session);
                $statutActuel = ! empty($session['full']) ? 'complet' : (string) ($session['status'] ?? '');
                $nomActuel = (string) ($session['title'] ?? $session['label'] ?? $session['name'] ?? $message->group_code);
                $modifie = (isset($snap['statut']) && $snap['statut'] !== $statutActuel)
                    || (isset($snap['horaire']) && $snap['horaire'] !== $horaireActuel)
                    || (isset($snap['groupe']) && $snap['groupe'] !== $nomActuel);

                return [
                    'url' => self::adresse($site, ['formation' => $programme->public_code, 'groupe' => $message->group_code]),
                    'libelle_lien' => 'Voir ce groupe sur la page actuelle',
                    'alerte' => $modifie ? 'Les informations actuelles de ce groupe (horaires ou disponibilité) ont changé depuis votre question.' : null,
                    'disponible' => true,
                ];
            }

            return [
                'url' => self::adresse($site, ['formation' => $programme->public_code]),
                'libelle_lien' => 'Voir cette formation sur la page actuelle',
                'alerte' => null,
                'disponible' => true,
            ];
        }

        if ($kind === 'classe' && $message->class_code) {
            $etat = $this->offres->handle($site, ['classe' => $message->class_code], $this->classesAccord($site));
            if ($etat['indisponible']) {
                return [
                    'url' => $baseUrl,
                    'libelle_lien' => 'Voir la page actuelle de l’établissement',
                    'alerte' => 'Cette classe n’est plus affichée sur la page actuelle.',
                    'disponible' => false,
                ];
            }

            return [
                'url' => self::adresse($site, ['classe' => $message->class_code]),
                'libelle_lien' => 'Voir cette classe sur la page actuelle',
                'alerte' => null,
                'disponible' => true,
            ];
        }

        return [
            'url' => $baseUrl,
            'libelle_lien' => 'Voir la page actuelle de l’établissement',
            'alerte' => null,
            'disponible' => true,
        ];
    }

    /** L'adresse de la page avec le choix, en codes publics seulement.
     * @param  array<string,string>  $codes
     */
    public static function adresse(Campus $site, array $codes): string
    {
        return $site->adressePublique().'/'.($codes ? '?'.Arr::query($codes) : '');
    }

    /** @return array<string,mixed>|null */
    private function sessionActive(CampusProgram $programme, string $code): ?array
    {
        $jour = now('Africa/Brazzaville')->toDateString();
        foreach ($programme->sessions ?? [] as $session) {
            if (($session['code'] ?? '') !== $code) {
                continue;
            }
            if (filled($session['ends_on'] ?? null) && $session['ends_on'] < $jour) {
                return null;
            }

            return $session;
        }

        return null;
    }

    /** @param array<string,mixed> $session */
    public static function resumeSession(array $session): string
    {
        $parties = [];
        $formaterHeure = static function (string $h): string {
            if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($h), $m)) {
                return (int) $m[1].' h'.($m[2] !== '00' ? ' '.$m[2] : '');
            }

            return trim($h);
        };
        if (! empty($session['slots']) && is_array($session['slots'])) {
            foreach ($session['slots'] as $creneau) {
                $jour = Enseignement::JOURS[$creneau['day'] ?? ''] ?? null;
                $debut = filled($creneau['start'] ?? null) ? $formaterHeure((string) $creneau['start']) : null;
                $fin = filled($creneau['end'] ?? null) ? $formaterHeure((string) $creneau['end']) : null;
                $segment = trim(implode(' ', array_filter([$jour, $debut && $fin ? $debut.' – '.$fin : $debut])));
                if ($segment !== '') {
                    $parties[] = $segment;
                }
            }
        } else {
            $jours = array_filter(array_map(fn ($j): ?string => Enseignement::JOURS[$j] ?? null, (array) ($session['days'] ?? [])));
            if ($jours !== []) {
                $parties[] = implode(', ', $jours);
            }
            $debut = filled($session['starts_at'] ?? null) ? $formaterHeure((string) $session['starts_at']) : null;
            $fin = filled($session['ends_at'] ?? null) ? $formaterHeure((string) $session['ends_at']) : null;
            if ($debut && $fin) {
                $parties[] = $debut.' – '.$fin;
            } elseif ($debut) {
                $parties[] = $debut;
            }
        }
        if (! empty($session['full']) || ($session['status'] ?? '') === 'complet') {
            $parties[] = 'Groupe complet';
        } elseif (($session['status'] ?? '') === 'inscriptions_ouvertes') {
            $parties[] = 'Inscriptions ouvertes';
        }

        return implode(' · ', $parties);
    }

    /** @return array<string,string> */
    private function classesAccord(Campus $site): array
    {
        $classes = [];
        $accordFrais = PublicationAgreement::query()->affiches()
            ->where('campus_id', $site->id)
            ->where('section', RubriquePublique::Frais)
            ->first();
        if ($accordFrais && $accordFrais->intact() && ! $accordFrais->expire()) {
            foreach ($accordFrais->payload['tarifs'] ?? [] as $tarif) {
                if (filled($tarif['classe'] ?? null)) {
                    $cle = RenseignementsPublics::codeClasse($tarif['cycle'] ?? 'autre', (string) $tarif['classe']);
                    $classes[$cle] = (string) $tarif['classe'];
                }
            }
        }

        return $classes;
    }

    /** @return array<string,mixed> */
    private function siteSeul(): array
    {
        return [
            'kind' => 'site',
            'program' => null,
            'program_id' => null,
            'program_public_code' => null,
            'group_code' => null,
            'class_code' => null,
            'label' => null,
            'detail' => null,
            'snapshot' => null,
            'sujet_defaut' => 'autre',
            'retour_query' => [],
        ];
    }
}
