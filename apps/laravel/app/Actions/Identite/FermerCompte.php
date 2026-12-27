<?php

namespace App\Actions\Identite;

use App\Actions\Assistance\SuivreDifficulte;
use App\Actions\Invitations\ClotureInvitation;
use App\Actions\Mandats\QuitterEcole;
use App\Actions\Mandats\RetirerMandat;
use App\Actions\Relais\GererCandidature;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Models\AcademicLink;
use App\Models\AccessCase;
use App\Models\ArchiveGrant;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Models\RelayApplication;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use App\Models\RepresentationRequest;
use App\Models\SchoolEnquiry;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Notifications\CompteFerme;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Fermer coupe tout de suite, effacer vient trente jours après. La ligne du compte reste : les décisions prises pour une école
 * la citent, et se lisent ensuite sans nom.
 */
final class FermerCompte
{
    public const JOURS = 30;

    public const NOM_EFFACE = 'Compte fermé';

    private const DOMAINE_EFFACE = '@compte-ferme.invalid';

    public function __construct(private QuitterEcole $quitter, private RetirerMandat $retirer, private SuivreDifficulte $aide, private GererCandidature $candidatures, private ClotureInvitation $cloture) {}

    /** @return Collection<int,SchoolMembership> Les directions que cette personne tient seule : une école ne reste jamais sans personne. */
    public function directionsSeules(User $compte): Collection
    {
        return $compte->schoolMemberships()->nonEchus()->where('role', RoleEcole::Directeur)->whereHas('institution', fn ($q) => $q->withoutTrashed())
            ->with(['institution', 'campus'])->orderBy('id')->get()->filter(fn (SchoolMembership $mandat): bool => $mandat->seuleDirection())->values();
    }

    /** Le travail pour NTanova, et l'argent d'un relais, se règlent avec quelqu'un avant de partir. */
    public function travailEnCours(User $compte): ?string
    {
        return match (true) {
            $compte->estRelais() || RelayPayoutCredit::query()->where('relay_id', $compte->id)->exists() || RelayPayoutTransfer::query()->where('relay_id', $compte->id)->exists() => 'relais',
            $compte->peutEnInterne('entrer') || $compte->roles()->exists() => 'equipe',
            default => null,
        };
    }

    public function fermer(User $personne): bool
    {
        $compte = DB::transaction(function () use ($personne): ?User {
            $compte = User::query()->lockForUpdate()->findOrFail($personne->id);
            if ($compte->closed_at) {
                return $compte;
            }
            $ecoles = $this->ecoles($compte);
            // L'école est tenue avant de compter ses directions : aucune ne change entre ce compte et le départ.
            Institution::query()->whereKey($ecoles)->orderBy('id')->lockForUpdate()->get();
            if ($this->travailEnCours($compte) !== null || $this->directionsSeules($compte)->isNotEmpty()) {
                return null;
            }
            foreach ($ecoles as $ecole) {
                $this->quitter->handle($compte, $ecole, null, $this->quitter->handle($compte, $ecole, null)['preuve']);
            }
            // Dans une école supprimée depuis, il ne reste que l'accès lui-même à retirer.
            foreach ($compte->schoolMemberships()->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->get() as $mandat) {
                $this->retirer->handle($mandat, RetirerMandat::DEPART, $compte);
            }
            foreach (AccessCase::query()->where('user_id', $compte->id)->whereIn('status', AccessCase::OUVERTES)->orderBy('id')->get() as $cas) {
                $this->aide->agir($compte, $cas->id, ['geste' => 'retirer', 'revision' => $cas->revision], 'auteur');
            }
            foreach (RelayApplication::query()->where('user_id', $compte->id)->where('status', 'attente')->get() as $candidature) {
                $this->candidatures->traiter($compte, $candidature->id, 'retirer', $candidature->revision);
            }
            // Une école n'attend pas une réponse qui ne viendra plus.
            SchoolEnquiry::query()->parAuteur($compte)->whereNull('withdrawn_at')->whereNull('closed_at')->update(['closed_at' => now(), 'closed_by' => $compte->id]);
            $compte->forceFill(['closed_at' => now()])->save();
            DB::table('oauth_access_tokens')->where('user_id', $compte->id)->update(['revoked' => true]);
            DB::table('password_reset_tokens')->where('email', $compte->email)->delete();
            activity('compte')->causedBy($compte)->event('compte_ferme')->log('Compte fermé par sa personne');

            return $compte;
        }, 3);
        if (! $compte) {
            return false;
        }
        if ($personne->closed_at === null && $compte->closed_at) {
            $compte->fermerAutresSessions();
            Notification::route('mail', $compte->email)->notify(new CompteFerme(self::effacementLe($compte)));
            $personne->refresh();
        }

        return true;
    }

    public function rouvrir(User $personne): void
    {
        DB::transaction(function () use ($personne): void {
            $compte = User::query()->lockForUpdate()->findOrFail($personne->id);
            abort_if($compte->erased_at !== null, 409);
            if ($compte->closed_at) {
                $compte->forceFill(['closed_at' => null])->save();
                activity('compte')->causedBy($compte)->event('compte_rouvert')->log('Compte rouvert par sa personne');
            }
        });
        $personne->refresh();
    }

    public static function effacementLe(User $compte): Carbon
    {
        return $compte->closed_at->copy()->addDays(self::JOURS);
    }

    /** Cette adresse remplace celle d'un compte effacé : personne ne la lit et rien ne s'y envoie. */
    public static function adresseEffacee(string $adresse): bool
    {
        return str_ends_with(mb_strtolower(trim($adresse)), self::DOMAINE_EFFACE);
    }

    /** Appelé chaque jour. Un compte rouvert entre-temps n'est plus dans la liste ; un second passage n'y trouve rien. */
    public function effacerEchus(): int
    {
        $total = 0;
        foreach (User::query()->whereNull('erased_at')->where('closed_at', '<=', now()->subDays(self::JOURS))->orderBy('id')->pluck('id') as $id) {
            $total += (int) DB::transaction(fn (): bool => $this->effacer($id), 3);
        }
        // Une invitation encore valable le jour de l'effacement garde son adresse jusqu'à sa fin : la voici finie.
        $restes = User::query()->whereNotNull('erased_at')->whereExists(SchoolInvitation::query()
            ->whereRaw('users.id in (school_invitations.recipient_id, school_invitations.accepted_by)')->whereColumn('school_invitations.email', '!=', 'users.email')
            ->where(fn ($q) => $q->where('school_invitations.status', '!=', StatutInvitation::EnAttente)->orWhere('school_invitations.expires_at', '<=', now())));
        foreach ($restes->orderBy('id')->get() as $compte) {
            DB::transaction(fn () => $this->oublierInvitations($compte, $compte->email), 3);
        }

        return $total;
    }

    private function effacer(string $id): bool
    {
        $compte = User::query()->lockForUpdate()->find($id);
        if (! $compte || $compte->erased_at || ! $compte->closed_at || $compte->closed_at->gt(now()->subDays(self::JOURS))) {
            return false;
        }
        $ancienne = $compte->email;
        $sansNom = 'ferme-'.$compte->id.self::DOMAINE_EFFACE;
        // L'adresse partie, seul ce lien retrouvera une invitation encore valable aujourd'hui.
        SchoolInvitation::query()->whereNull('recipient_id')->whereRaw('lower(email) = ?', [mb_strtolower($ancienne)])->update(['recipient_id' => $compte->id]);
        $this->oublierInvitations($compte, $sansNom);
        DB::table('passkeys')->where('user_id', $compte->id)->delete();
        DB::table('browser_connections')->where('user_id', $compte->id)->delete();
        DB::table('oauth_access_tokens')->where('user_id', $compte->id)->delete();
        DB::table('sessions')->where('user_id', $compte->id)->delete();
        DB::table('password_reset_tokens')->where('email', $ancienne)->delete();
        $this->oublierCourriers($ancienne);
        Cache::forget('adresse-en-attente:'.$compte->id);
        $compte->forceFill(['name' => self::NOM_EFFACE, 'email' => $sansNom, 'email_verified_at' => null, 'password' => null, 'google_subject' => null, 'remember_token' => null,
            'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'backup_two_factor_secret' => null, 'erased_at' => now()])->save();
        activity('compte')->performedOn($compte)->event('compte_efface')->log('Nom et adresse effacés après la fermeture');

        return true;
    }

    /** Finies seulement. Une échue est d'abord marquée expirée : deux en attente au même lieu ne peuvent pas porter la même adresse. */
    private function oublierInvitations(User $compte, string $sansNom): void
    {
        $siennes = fn () => SchoolInvitation::query()->where(fn ($q) => $q->where('recipient_id', $compte->id)->orWhere('accepted_by', $compte->id))->where('email', '!=', $sansNom);
        foreach ($siennes()->overdue()->orderBy('id')->lockForUpdate()->get() as $echue) {
            $this->cloture->expirer($echue);
        }
        $finies = fn () => $siennes()->where('status', '!=', StatutInvitation::EnAttente);
        foreach ($finies()->distinct()->pluck('email') as $adresse) {
            // Reprise par un autre compte, l'adresse n'est plus la sienne : ces courriers non plus.
            if (User::query()->whereKeyNot($compte->id)->whereRaw('lower(email) = ?', [$adresse])->doesntExist()) {
                $this->oublierCourriers($adresse);
            }
        }
        $finies()->update(['email' => $sansNom]);
    }

    /** Un courrier en échec garde l'adresse à laquelle il devait partir. Entière : « ana@… » n'est pas « mariana@… ». */
    private function oublierCourriers(string $adresse): void
    {
        $entiere = "/(?<![\\p{L}\\p{N}.!#$%*+^_`{|}~'-])".preg_quote($adresse, '/').'(?![\p{L}\p{N}_-]|\.[\p{L}\p{N}])/iu';
        $enJson = trim((string) json_encode(mb_strtolower($adresse)), '"');
        foreach (DB::table('failed_jobs')->select('id', 'payload')->whereRaw('position(? in lower(payload)) > 0', [$enJson])->lazyById(100) as $courrier) {
            $textes = Arr::flatten((array) json_decode($courrier->payload, true));
            if (Arr::first($textes, fn (mixed $texte): bool => is_string($texte) && preg_match($entiere, $texte) === 1) !== null) {
                DB::table('failed_jobs')->where('id', $courrier->id)->delete();
            }
        }
    }

    /** @return Collection<int,string> Toutes les écoles où cette personne a encore quelque chose d'ouvert. */
    private function ecoles(User $compte): Collection
    {
        $duSite = fn (Collection $sites): Collection => Campus::query()->withTrashed()->whereKey($sites)->pluck('institution_id');
        $ids = $compte->schoolMemberships()->whereNull('revoked_at')->pluck('institution_id')
            ->concat(SchoolOwnership::query()->where('user_id', $compte->id)->whereNull('revoked_at')->pluck('institution_id'))
            ->concat(SchoolInvitation::query()->pending()->addressedTo($compte->email, $compte->id)->pluck('institution_id'))
            ->concat($duSite(RepresentationRequest::query()->ouvertes()->where('user_id', $compte->id)->pluck('campus_id')))
            ->concat($duSite(AcademicLink::query()->where('user_id', $compte->id)->whereIn('status', AcademicLink::OUVERTS)->pluck('campus_id')))
            ->concat($duSite(TeachingAssignment::query()->where('user_id', $compte->id)->whereNull('revoked_at')->where('ends_at', '>', now())->with('groupe')->get()->pluck('groupe.campus_id')))
            ->concat(Enrollment::query()->whereKey(ArchiveGrant::query()->where('user_id', $compte->id)->whereNull('revoked_at')->where('expires_at', '>', now())->pluck('enrollment_id'))->pluck('institution_id'));

        return Institution::query()->whereKey($ids->unique()->values())->orderBy('id')->pluck('id');
    }
}
