<?php

namespace App\Actions\Pages;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Rubriques\ContenuRubrique;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\PageConfirmation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Une école sans compte a relu sa page et dit oui : le fondateur habilité note qui, quel jour et par quel moyen. Le même geste
 * renouvelle ce oui après une correction. Seule la date paraît ; la preuve reste privée.
 */
final readonly class NoterOui
{
    public const MOYENS = ['appel' => 'Téléphone', 'whatsapp' => 'WhatsApp', 'sur_place' => 'Sur place', 'formulaire' => 'Formulaire'];

    public function __construct(private VerifierRepresentationSite $representation, private EmpreinteDePage $empreintes) {}

    /** La version lue et la personne sont liées au formulaire présenté. */
    public function preuve(Campus $site, User $agent): string
    {
        return hash_hmac('sha256', json_encode(['oui', $agent->id, $this->empreintes->pour([$site->id])[$site->id]], JSON_THROW_ON_ERROR), config('app.key'));
    }

    /** Ce qui empêche de noter le oui de cette école ; null quand rien ne l'empêche. */
    public function obstacle(Campus $site): ?string
    {
        return match (true) {
            $site->publication !== Publication::Publiee || $site->public_number === null => 'Publie d’abord la page : l’école doit pouvoir la relire.',
            DesaccordOuvert::sur($site) => DesaccordOuvert::MOTIF,
            $this->representation->aUnCompte($site) => 'Cette école a un compte : la direction peut confirmer sa page elle-même, dans son espace.',
            default => $this->representation->motifBlocage($site),
        };
    }

    /**
     * @param  array<string,mixed>  $champs
     *
     * @throws ValidationException
     */
    public function noter(User $acteur, string $siteId, array $champs): PageConfirmation
    {
        return DB::transaction(function () use ($acteur, $siteId, $champs): PageConfirmation {
            $agent = $this->agent($acteur);
            $site = Campus::query()->active()->lockForUpdate()->findOrFail($siteId);
            $site->institution()->sharedLock()->first(['id']);
            if (($obstacle = $this->obstacle($site)) !== null) {
                throw ValidationException::withMessages(['oui' => $obstacle]);
            }
            $valides = $this->valider($champs);
            if (! hash_equals($this->preuve($site, $agent), $valides['preuve'])) {
                throw ValidationException::withMessages(['oui' => 'La page a changé depuis l’ouverture de cet écran. Relis-la, puis recommence si le oui de l’école vaut encore.']);
            }
            $empreinte = $this->empreintes->pour([$site->id])[$site->id];
            $texte = fn (string $champ): ?string => filled($valides[$champ] ?? null) ? Str::squish($valides[$champ]) : null;
            $temoin = ['fonction' => $valides['oui_qui'], 'canal' => $valides['oui_canal'], 'nom' => $texte('nom'), 'trace' => $texte('trace')];
            // Un deuxième appui ne note rien de plus.
            $deja = PageConfirmation::query()->where('campus_id', $site->id)->where('source', PageConfirmation::NOTE)->where('author_id', $agent->id)
                ->where('page_fingerprint', $empreinte)->whereNull('closed_at')->get()
                ->first(fn (PageConfirmation $oui): bool => $oui->jour() === $valides['oui_le'] && $oui->evidence === $temoin);
            if ($deja !== null) {
                return $deja;
            }
            $oui = new PageConfirmation;
            $oui->forceFill(['campus_id' => $site->id, 'source' => PageConfirmation::NOTE, 'author_id' => $agent->id, 'evidence' => $temoin,
                'fingerprint' => $empreinte, 'page_fingerprint' => $empreinte,
                // Midi garde le même jour dans tous les fuseaux ; aujourd'hui, l'instant présent n'est jamais à venir.
                'confirmed_at' => Carbon::createFromFormat('Y-m-d H:i:s', $valides['oui_le'].' 12:00:00', 'Africa/Brazzaville')->min(now()),
            ])->save();
            activity('accords')->performedOn($oui)->causedBy($agent)->event('noter_oui')->withProperties(['site' => $site->id])->log('Oui de l’école à sa page');

            return $oui;
        }, 3);
    }

    /** Un oui noté par erreur ne compte plus ; sa trace reste. */
    public function annuler(User $acteur, string $siteId, string $id, string $motif): void
    {
        DB::transaction(function () use ($acteur, $siteId, $id, $motif): void {
            $agent = $this->agent($acteur);
            Campus::query()->lockForUpdate()->findOrFail($siteId);
            $oui = PageConfirmation::query()->where('campus_id', $siteId)->where('source', PageConfirmation::NOTE)->lockForUpdate()->findOrFail($id);
            if ($oui->closed_at !== null) {
                return;
            }
            $oui->forceFill(['closed_at' => now(), 'closed_by' => $agent->id, 'closed_reason' => $motif])->save();
            activity('accords')->performedOn($oui)->causedBy($agent)->event('annuler_oui')->withProperties(['site' => $siteId])->log('Oui de l’école à sa page');
        }, 3);
    }

    private function agent(User $acteur): User
    {
        $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
        abort_unless($agent->peutEnInterne('publier_sans_compte'), 403);

        return $agent;
    }

    /**
     * @param  array<string,mixed>  $champs
     * @return array<string,mixed>
     */
    private function valider(array $champs): array
    {
        return Validator::make($champs, [
            'preuve' => 'required|string|size:64',
            'oui_le' => 'required|date_format:Y-m-d|before_or_equal:'.now('Africa/Brazzaville')->toDateString(),
            'oui_qui' => ['required', Rule::in(array_keys(ContenuRubrique::FONCTIONS_ACCORD))],
            'oui_canal' => ['required', Rule::in(array_keys(self::MOYENS))],
            'nom' => 'nullable|string|max:120',
            'trace' => 'nullable|string|max:400',
            'relue' => 'accepted',
        ], [
            'oui_le.required' => 'Indique le jour où l’école a dit oui.',
            'oui_le.before_or_equal' => 'Le jour du oui ne peut pas être à venir.',
            'oui_qui.required' => 'Indique qui a dit oui.',
            'oui_canal.required' => 'Indique par quel moyen l’école a répondu.',
            'relue.accepted' => 'Coche la case : l’école a dit oui à la page telle qu’elle est aujourd’hui.',
        ])->validate();
    }
}
