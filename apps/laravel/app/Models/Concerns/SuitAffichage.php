<?php

namespace App\Models\Concerns;

use App\Support\Demandes\MotsDEtat;
use App\Support\Enseignement;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Ce qui a été publié est relu tout seul sur la page publique, et se dit partout avec les mêmes phrases.
 * Le modèle nomme ses états dans AFFICHAGE : pas encore visible, toujours pas visible, en ligne.
 *
 * @property Carbon|null $observed_at
 * @property Carbon|null $next_check_at
 * @property int $check_attempts
 */
trait SuitAffichage
{
    protected function initializeSuitAffichage(): void
    {
        $this->attributes['check_attempts'] ??= 0;
        $this->mergeCasts(['observed_at' => 'datetime', 'next_check_at' => 'datetime', 'check_attempts' => 'integer']);
    }

    /** @param Builder<static> $query */
    #[Scope]
    protected function aControler(Builder $query): void
    {
        $query->whereIn('status', [self::AFFICHAGE[0], self::AFFICHAGE[1]])
            ->where(fn (Builder $q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()));
    }

    /** Rien n'en est paru : la page publique ne la montre pas encore. @param Builder<static> $query */
    #[Scope]
    protected function pasEncoreParue(Builder $query): void
    {
        $query->whereNotIn('status', self::AFFICHAGE);
    }

    public function attendControle(): bool
    {
        return in_array($this->status, [self::AFFICHAGE[0], self::AFFICHAGE[1]], true);
    }

    public function estEnLigne(): bool
    {
        return $this->status === self::AFFICHAGE[2];
    }

    /** Un retrait réussit quand la page ne montre plus rien : ses phrases le disent. */
    public function estRetrait(): bool
    {
        return in_array($this->getAttribute('operation'), ['retirer', 'retirer_groupe'], true);
    }

    /** Une phrase, la même dans chaque écran. L'administration tutoie, l'école est vouvoyée. */
    public function etat(bool $ecole = false): string
    {
        return match ($this->status) {
            // L'école ne lit jamais « En ligne » avant que la page ait été relue, et aucune heure de contrôle : elle ne peut rien en faire.
            self::AFFICHAGE[0] => match (true) {
                ! $ecole => ($this->check_attempts === 0 ? 'À vérifier, contrôle ' : 'À vérifier, nouvel essai ').self::moment($this->prochainControle()),
                $this->check_attempts === 0 => ($this->estRetrait() ? 'Retrait publié' : 'Publié').', votre page se met à jour',
                default => $this->estRetrait() ? 'Encore visible, votre page se met à jour' : 'Pas encore visible, votre page se met à jour',
            },
            self::AFFICHAGE[1] => ($this->estRetrait() ? 'Toujours visible : ' : 'Toujours pas visible : ').($ecole ? 'prévenez' : 'préviens').' NTanova',
            self::AFFICHAGE[2] => ($this->estRetrait() ? 'Retiré de la page' : 'En ligne').($this->observed_at && ! $ecole ? ', vérifié '.self::moment($this->observed_at) : ''),
            default => MotsDEtat::mot($this->status, $ecole, $this->estRetrait()),
        };
    }

    /** Pour l'école, ce que NTanova vient de publier n'attend plus rien : ce n'est pas la couleur d'une demande en attente. */
    public function pastille(bool $ecole = false): string
    {
        if ($ecole && $this->status === self::AFFICHAGE[0] && $this->check_attempts === 0) {
            return 'pastille-publie';
        }

        return match ($this->status) {
            self::AFFICHAGE[1], 'refusee', 'refuse' => 'pastille-urgent',
            self::AFFICHAGE[2] => $this->estRetrait() ? 'pastille-incomplet' : 'pastille-publie',
            'retiree', 'retire', 'remplacee', 'remplace', 'sans_reponse' => 'pastille-incomplet',
            default => 'pastille-attente',
        };
    }

    /**
     * Note un essai : réussi sans défaut, sinon reprogrammé de plus en plus loin. Au cinquième, l'écran demande de l'aide,
     * et la page reste relue quatre fois par jour. Le défaut va au journal du serveur, sans rien de ce que l'école a écrit.
     */
    public function noterControle(?string $defaut): void
    {
        $avant = $this->status;
        $this->check_attempts++;
        if ($defaut === null) {
            $this->status = self::AFFICHAGE[2];
            $this->observed_at = now();
            $this->next_check_at = null;
        } else {
            $this->status = self::AFFICHAGE[$this->check_attempts < 5 ? 0 : 1];
            $this->observed_at = null;
            $this->next_check_at = self::passage()->addMinutes([5, 10, 20, 40][$this->check_attempts - 1] ?? 360);
            Log::log($this->check_attempts === 5 ? 'error' : 'warning', 'Un changement publié ne se voit pas encore sur la page publique.', [
                'raison' => $defaut, 'demande' => class_basename($this).' '.$this->getKey(), 'site' => $this->campus_id, 'essai' => $this->check_attempts,
            ]);
        }
        // La date de l'historique reste celle de la publication.
        static::withoutTimestamps(fn (): bool => $this->save());
        if ($this->status !== $avant) {
            $this->tracer(null, $this->status);
        }
    }

    private function prochainControle(): CarbonInterface
    {
        $passage = self::passage()->addMinutes(5);

        return $this->next_check_at?->greaterThan($passage) ? $this->next_check_at : $passage;
    }

    /** Le dernier passage du planificateur : 14 h 05 pour 14 h 07. */
    private static function passage(): Carbon
    {
        $instant = now()->startOfMinute();

        return $instant->subMinutes($instant->minute % 5);
    }

    private static function moment(CarbonInterface $instant): string
    {
        $congo = $instant->copy()->timezone('Africa/Brazzaville');
        $heure = 'à '.$congo->format('G \h i');

        return $congo->isSameDay(now('Africa/Brazzaville')) ? $heure : 'le '.Enseignement::date($congo).' '.$heure;
    }
}
