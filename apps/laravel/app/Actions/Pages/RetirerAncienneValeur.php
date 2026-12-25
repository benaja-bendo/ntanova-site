<?php

namespace App\Actions\Pages;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\PublicationAgreement;
use App\Models\User;
use App\Support\TelephoneCongo;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Un prix ou un numéro repris de l'ancien site paraît sans accord enregistré ici. Il quitte la page sans qu'aucun accord soit
 * inventé, et la décision garde qui et quand. Une seule règle, deux portes : NTanova pour une école sans compte, qui dit pourquoi ;
 * l'école elle-même pour ses prix, dès qu'elle a un compte.
 */
final readonly class RetirerAncienneValeur
{
    /** Le geste noté dans les décisions, par rubrique. */
    public const GESTES = ['frais' => 'retirer_ancien_prix', 'telephone' => 'retirer_ancien_numero'];

    /** Le même geste fait par l'école. Son ancien numéro, lui, part par le retrait urgent. */
    public const GESTES_ECOLE = ['frais' => 'retirer_ancien_prix_ecole'];

    public function __construct(private VerifierRepresentationSite $representation, private NiveauDePage $niveaux, private AccordDePublication $accords, private NumeroEnseigne $enseigne) {}

    /**
     * L'ancienne valeur que la page montre aujourd'hui ; null quand elle n'en montre pas, ou qu'un accord l'a remplacée.
     *
     * @return array{lignes:list<string>,dates:list<string>,preuve:string,enseigne:string|null}|null
     */
    public function lire(Campus $site, RubriquePublique $section): ?array
    {
        if ($site->publication !== Publication::Publiee || $site->public_number === null || $this->accordEnLigne($site, $section)) {
            return null;
        }
        if ($section === RubriquePublique::Frais) {
            $frais = $site->fees()->actifs()->orderByDesc('confirmed_on')->orderBy('level_label')->orderBy('id')->get();
            $lignes = array_values($frais->map(fn (CampusFee $tarif): string => $tarif->texte())->all());
            $dates = array_values($frais->pluck('confirmed_on')->filter()->unique()->sort()->all());
        } else {
            $lignes = $site->public_phone !== null && $site->public_phone_agreed_on !== null ? ['+'.$site->public_phone] : [];
            $dates = array_filter([$site->public_phone_agreed_on]);
        }
        if ($lignes === []) {
            return null;
        }
        $enseigne = $section === RubriquePublique::Telephone ? $this->enseigne->public($site) : null;

        return [
            'lignes' => $lignes, 'dates' => $dates,
            'preuve' => hash_hmac('sha256', json_encode(['ancienne', $site->id, $section->value, $lignes, $dates], JSON_THROW_ON_ERROR), config('app.key')),
            // Un autre numéro peint sur l'enseigne prend la place de celui-ci, avec sa propre mention.
            'enseigne' => $enseigne !== null && ! TelephoneCongo::memesNumeros($enseigne, $site->public_phone) ? '+'.$enseigne : null,
        ];
    }

    /** Après un deuxième appui comme depuis un deuxième onglet, sans laisser croire que ce geste vient d'agir. */
    public function dejaFait(RubriquePublique $section, int $nombre): string
    {
        return 'C’est déjà retiré. '.match (true) {
            $section === RubriquePublique::Telephone => 'Ce numéro n’est plus sur la page.',
            $nombre > 1 => 'Ces prix ne sont plus sur la page.',
            default => 'Ce prix n’est plus sur la page.',
        };
    }

    /** La page montre un prix ou un numéro qui se retire sur l'écran des accords : ancien, ou donné avec un accord. */
    public function montre(Campus $site, RubriquePublique $section): bool
    {
        return $site->publication === Publication::Publiee && ($this->accordEnLigne($site, $section) || $this->lire($site, $section) !== null);
    }

    /**
     * Un deuxième appui, ou un deuxième onglet de la même personne, ne refait rien.
     *
     * @return array{lignes:list<string>,deja:bool} Ce qui a quitté la page, et si c'était déjà fait.
     *
     * @throws ValidationException
     */
    public function handle(User $acteur, string $siteId, RubriquePublique $section, string $preuve, string $motif): array
    {
        return DB::transaction(function () use ($acteur, $siteId, $section, $preuve, $motif): array {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('publier'), 403);
            $site = Campus::query()->whereHas('institution')->lockForUpdate()->findOrFail($siteId);
            if ($this->lire($site, $section) !== null && $this->representation->aUnCompte($site)) {
                throw ValidationException::withMessages(['representation' => 'Cette école a un compte : c’est à elle de décider. Rien n’a été retiré.']);
            }

            return $this->oter($site, $agent, $section, $preuve, self::GESTES[$section->value], $motif);
        }, 3);
    }

    /**
     * L'école retire elle-même son ancien prix, avec le droit qui lui sert à retirer un accord donné ici, et sans raison à donner.
     *
     * @return array{lignes:list<string>,deja:bool}
     *
     * @throws ValidationException
     */
    public function parEcole(User $auteur, string $mandatId, string $siteId, string $preuve): array
    {
        return DB::transaction(function () use ($auteur, $mandatId, $siteId, $preuve): array {
            $site = Campus::query()->active()->lockForUpdate()->findOrFail($siteId);
            $this->accords->autoriser($auteur, $mandatId, $site, RubriquePublique::Frais);

            return $this->oter($site, $auteur, RubriquePublique::Frais, $preuve, self::GESTES_ECOLE['frais'], '', $mandatId);
        }, 3);
    }

    /** @return array{lignes:list<string>,deja:bool} */
    private function oter(Campus $site, User $acteur, RubriquePublique $section, string $preuve, string $geste, string $motif, ?string $mandatId = null): array
    {
        $ancienne = $this->lire($site, $section);
        if ($ancienne === null) {
            $deja = $this->accordEnLigne($site, $section) ? null : $this->dejaRetirees($acteur, $site, $geste, $preuve);
            if ($deja !== null) {
                return ['lignes' => $deja, 'deja' => true];
            }
            throw ValidationException::withMessages(['ancienne' => ($section === RubriquePublique::Frais
                ? 'Ces anciens prix ne sont déjà plus sur la page.' : 'Cet ancien numéro n’est déjà plus sur la page.').' Rien d’autre n’a changé.']);
        }
        if (! hash_equals($ancienne['preuve'], $preuve)) {
            throw ValidationException::withMessages(['ancienne' => 'La page a changé depuis l’ouverture de cet écran. Rien n’a été retiré. '
                .($mandatId === null ? 'Relis, puis recommence.' : 'Relisez, puis recommencez.')]);
        }

        // Un simple retrait : le oui de l'école vaut pour ce qui reste.
        $ouis = $this->niveaux->retenir($site);
        if ($section === RubriquePublique::Frais) {
            $site->fees()->whereNull('retired_at')->update(['retired_at' => now()]);
        } else {
            $site->masquerNumero((string) $site->public_phone);
        }
        $site->page_version++;
        $site->save();
        $this->niveaux->prolonger($ouis, $mandatId);

        DB::table('publication_decisions')->insert([
            'campus_id' => $site->id, 'actor_id' => $acteur->id, 'action' => $geste, 'reason' => encrypt($motif),
            'private_snapshot' => encrypt(['lignes' => $ancienne['lignes'], 'dates' => $ancienne['dates'], 'preuve' => $preuve, 'mandat' => $mandatId]),
            'version' => $site->page_version, 'created_at' => now(),
        ]);
        activity('page')->performedOn($site)->causedBy($acteur)->event($geste)
            ->withProperties(['version' => $site->page_version] + ($mandatId === null ? [] : ['mandat' => $mandatId]))->log('Ancienne valeur retirée de la page');

        return ['lignes' => $ancienne['lignes'], 'deja' => false];
    }

    /** @return list<string> Les gestes de cette origine : « ecole », « ntanova », ou les deux. */
    public static function gestes(string $origine = ''): array
    {
        return [...($origine === 'ecole' ? [] : array_values(self::GESTES)), ...($origine === 'ntanova' ? [] : array_values(self::GESTES_ECOLE))];
    }

    /**
     * Les retraits notés, relus pour l'historique interne.
     *
     * @param  list<int|string>  $ids
     * @return array<int,array{site:string,section:RubriquePublique,acteur:string,ecole:bool,date:string,lignes:list<string>,motif:string}>
     */
    public static function relire(array $ids): array
    {
        return DB::table('publication_decisions')->whereIn('id', $ids)->whereIn('action', self::gestes())->get()
            ->mapWithKeys(fn (object $ligne): array => [(int) $ligne->id => [
                'site' => $ligne->campus_id, 'section' => RubriquePublique::from((string) (array_search($ligne->action, self::GESTES, true) ?: array_search($ligne->action, self::GESTES_ECOLE, true))),
                'acteur' => $ligne->actor_id, 'ecole' => in_array($ligne->action, self::GESTES_ECOLE, true), 'date' => $ligne->created_at,
                'lignes' => self::ouvrir($ligne->private_snapshot)['lignes'] ?? [], 'motif' => (string) (self::ouvrir($ligne->reason) ?? ''),
            ]])->all();
    }

    /** @return array<int,array{site:string,section:RubriquePublique,acteur:string,ecole:bool,date:string,lignes:list<string>,motif:string}> */
    public static function duSite(Campus $site): array
    {
        return self::relire(array_values(DB::table('publication_decisions')->where('campus_id', $site->id)->whereIn('action', self::gestes())
            ->orderByDesc('id')->limit(8)->pluck('id')->all()));
    }

    private function accordEnLigne(Campus $site, RubriquePublique $section): bool
    {
        return PublicationAgreement::query()->affiches()->where('campus_id', $site->id)->where('section', $section)->get()
            ->contains(fn (PublicationAgreement $accord): bool => ! $accord->expire());
    }

    /** @return list<string>|null Ce que cette personne vient déjà de retirer depuis ce même écran. */
    private function dejaRetirees(User $acteur, Campus $site, string $geste, string $preuve): ?array
    {
        $derniere = self::ouvrir(DB::table('publication_decisions')->where('campus_id', $site->id)->where('actor_id', $acteur->id)
            ->where('action', $geste)->orderByDesc('id')->value('private_snapshot'));

        return is_array($derniere) && hash_equals($derniere['preuve'], $preuve) ? $derniere['lignes'] : null;
    }

    /** Une clé de chiffrement changée ne doit pas fermer l'historique. */
    private static function ouvrir(?string $secret): mixed
    {
        try {
            return $secret === null ? null : decrypt($secret);
        } catch (DecryptException) {
            return null;
        }
    }
}
