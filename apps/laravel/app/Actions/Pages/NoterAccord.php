<?php

namespace App\Actions\Pages;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Rubriques\ContenuRubrique;
use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\PublicationAgreement;
use App\Models\User;
use App\Support\TelephoneCongo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Une école sans compte dit OUI au téléphone ou sur place : le fondateur habilité note ce qu'elle autorise, qui l'a dit,
 * quel jour et par quel moyen. Rien ne paraît ici : la publication est un deuxième geste, après l'aperçu.
 */
final readonly class NoterAccord
{
    public const PAGE_ABSENTE = 'Publie d’abord la page de cette école : l’accord se note ensuite.';

    public const ECOLE_AVEC_COMPTE = 'Cette école a un compte : elle donne son accord elle-même, dans « Page publique » de son espace. Demande-le-lui.';

    public function __construct(private VerifierRepresentationSite $representation) {}

    /** La version lue et la personne sont liées au formulaire présenté. */
    public function preuve(Campus $site, RubriquePublique $section, User $agent): string
    {
        $dernier = $this->derniere($site, $section);

        return hash_hmac('sha256', json_encode(['noter', $site->id, $site->institution_id, $section->value, $agent->id,
            $dernier?->edition, $dernier?->revision], JSON_THROW_ON_ERROR), config('app.key'));
    }

    /** Ce qui empêche de noter un accord pour cette école ; null quand rien ne l'empêche. */
    public function obstacle(Campus $site): ?string
    {
        return match (true) {
            $site->publication !== Publication::Publiee || $site->public_number === null => self::PAGE_ABSENTE,
            DesaccordOuvert::sur($site) => DesaccordOuvert::MOTIF,
            $this->representation->aUnCompte($site) => self::ECOLE_AVEC_COMPTE,
            default => $this->representation->motifBlocage($site),
        };
    }

    /**
     * @param  array<string,mixed>  $champs
     *
     * @throws ValidationException
     */
    public function noter(User $acteur, string $siteId, RubriquePublique $section, array $champs): PublicationAgreement
    {
        return DB::transaction(function () use ($acteur, $siteId, $section, $champs): PublicationAgreement {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('publier_sans_compte'), 403);
            $site = Campus::query()->active()->lockForUpdate()->findOrFail($siteId);
            if (($obstacle = $this->obstacle($site)) !== null) {
                throw ValidationException::withMessages(['representation' => $obstacle]);
            }
            [$contenu, $temoin, $jour] = $this->valider($section, $champs);

            $versions = PublicationAgreement::query()->where('campus_id', $siteId)->where('section', $section);
            $attente = (clone $versions)->whereIn('status', PublicationAgreement::EN_ATTENTE)->lockForUpdate()->first();
            if ($attente !== null && $attente->note() && $attente->author_id === $agent->id && $attente->jour() === $jour
                && ConflitElement::memes([$attente->payload, $attente->evidence], [$contenu, $temoin])) {
                return $attente;
            }
            if (! hash_equals($this->preuve($site, $section, $agent), (string) $champs['preuve'])) {
                throw ValidationException::withMessages(['accord' => 'Une autre version a été enregistrée depuis l’ouverture de cette page. Relis-la, puis recommence si besoin.']);
            }
            if ($attente !== null && (! $attente->note() || $attente->confirmed_at !== null)) {
                throw ValidationException::withMessages(['accord' => 'Un accord donné par l’école attend déjà. Traite-le d’abord.']);
            }
            $attente?->clore($agent, 'remplace');

            $accord = new PublicationAgreement;
            $accord->forceFill(['campus_id' => $siteId, 'author_id' => $agent->id, 'source' => PublicationAgreement::NOTE,
                'edition' => (int) $versions->max('edition') + 1, 'section' => $section, 'payload' => $contenu, 'evidence' => $temoin,
                // Midi garde le même jour dans tous les fuseaux où cette date est relue.
                'agreed_at' => Carbon::createFromFormat('Y-m-d H:i:s', $jour.' 12:00:00', 'Africa/Brazzaville'),
                'status' => 'verifie', 'verified_by' => $agent->id, 'verified_at' => now()]);
            $accord->fingerprint = $accord->empreinte();
            $accord->save();
            $accord->tracer($agent, 'noter');

            return $accord;
        }, 3);
    }

    public function derniere(Campus $site, RubriquePublique $section): ?PublicationAgreement
    {
        return PublicationAgreement::query()->where('campus_id', $site->id)->where('section', $section)->orderByDesc('edition')->first();
    }

    /**
     * Tout ce qui manque se dit en une fois : l'accord, sa date et le contenu.
     *
     * @param  array<string,mixed>  $champs
     * @return array{array<string,mixed>, array{fonction:string,canal:string,nom:string|null,trace:string|null}, string}
     */
    private function valider(RubriquePublique $section, array $champs): array
    {
        $jour = now('Africa/Brazzaville')->toDateString();
        $accord = Validator::make($champs, [
            'preuve' => 'required|string|size:64',
            'accord' => 'accepted',
            'accord_le' => 'required|date_format:Y-m-d|before_or_equal:'.$jour,
            'accord_qui' => ['required', Rule::in(array_keys(ContenuRubrique::FONCTIONS_ACCORD))],
            'accord_canal' => ['required', Rule::in(array_keys(ContenuRubrique::CANAUX_ACCORD))],
            'nom' => 'nullable|string|max:120',
            'trace' => 'nullable|string|max:400',
            'fin' => 'nullable|date_format:Y-m-d|after_or_equal:'.$jour,
        ], [
            'accord.accepted' => 'Coche la case : l’école a dit oui à cette publication.',
            'accord_le.required' => 'Indique le jour où l’école a dit oui.',
            'accord_le.before_or_equal' => 'Le jour de l’accord ne peut pas être à venir.',
            'accord_qui.required' => 'Indique qui a donné l’accord.',
            'accord_canal.required' => 'Indique comment l’accord a été donné.',
            'fin.after_or_equal' => 'Le dernier jour doit être aujourd’hui ou plus tard.',
        ]);
        $erreurs = $accord->errors()->messages();
        if ($section === RubriquePublique::Telephone && is_string($champs['numero'] ?? null)) {
            $champs['numero'] = TelephoneCongo::normaliser($champs['numero']) ?? $champs['numero'];
        }
        $contenu = [];
        try {
            $contenu = $section->contenu($champs);
        } catch (ValidationException $refus) {
            $erreurs = $refus->errors() + $erreurs;
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }
        $texte = fn (string $champ): ?string => filled($champs[$champ] ?? null) ? Str::squish($champs[$champ]) : null;

        return [
            $contenu + (filled($champs['fin'] ?? null) ? ['fin' => $champs['fin']] : []),
            ['fonction' => $champs['accord_qui'], 'canal' => $champs['accord_canal'], 'nom' => $texte('nom'), 'trace' => $texte('trace')],
            $champs['accord_le'],
        ];
    }
}
