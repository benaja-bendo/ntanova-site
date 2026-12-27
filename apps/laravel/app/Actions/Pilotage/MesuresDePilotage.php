<?php

namespace App\Actions\Pilotage;

use App\Models\SchoolEnquiry;
use App\Models\SchoolReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Quatre nombres qui changent ce qu'on fait ensuite. Chacun a son unité, sa période, et sort du même calcul que la liste qu'il ouvre.
 * Une semaine : sept jours du Congo, aujourd'hui compris. Celle d'avant : les sept jours juste avant.
 */
final readonly class MesuresDePilotage
{
    public const JOURS = 7;

    /** Les gestes qui acceptent un relevé. Les deux premiers créent un lieu ; le dernier complète une fiche déjà connue. */
    private const ACCEPTER = ['creer', 'ajouter', 'rattacher'];

    public function __construct(private ListesDuCatalogue $listes) {}

    /** Le premier jour de la semaine en cours, ou d'une semaine plus ancienne. */
    public static function debut(int $semainesAvant = 0): CarbonImmutable
    {
        return CarbonImmutable::now('Africa/Brazzaville')->startOfDay()->subDays(self::JOURS * ($semainesAvant + 1) - 1)->utc();
    }

    /**
     * Pour qui ouvre les écoles et les relevés. Le travail en retard, lui, se compte avec la file de chaque personne.
     *
     * @return array{en_ligne:int, utiles:int, a_completer:int, questions:array{recues:int, repondues:int, avant_recues:int, avant_repondues:int, ecoles:int}, releves:array{acceptes:int, nouveaux:int, connus:int, avant:int}}
     */
    public function lire(): array
    {
        $enLigne = $this->listes->compter('en_ligne');
        $aCompleter = $this->listes->compter('a_completer');

        return ['en_ligne' => $enLigne, 'utiles' => $enLigne - $aCompleter, 'a_completer' => $aCompleter, 'questions' => $this->questions(), 'releves' => $this->releves()];
    }

    /**
     * Les relevés de terrain acceptés depuis ce jour, avec le jour et le geste. Un relevé ne s'accepte qu'une fois.
     *
     * @return Builder<SchoolReport>
     */
    public static function acceptes(CarbonImmutable $depuis): Builder
    {
        $gestes = DB::table('activity_log')->select(['subject_id', 'event as geste', 'created_at as accepte_le'])
            ->where('subject_type', (new SchoolReport)->getMorphClass())->whereIn('event', self::ACCEPTER)->where('created_at', '>=', $depuis);

        return SchoolReport::query()->where('origin', 'relais')->where('status', 'rattache')
            ->joinSub($gestes, 'acceptation', 'acceptation.subject_id', '=', 'school_reports.id');
    }

    /** Une question compte une fois, au jour de son envoi, quel que soit le nombre de réponses. Retirée ou signalée sans réponse, elle n'attend plus l'école.
     * @return array{recues:int, repondues:int, avant_recues:int, avant_repondues:int, ecoles:int} */
    private function questions(): array
    {
        $semaine = self::debut();
        $lu = SchoolEnquiry::query()->whereNull('withdrawn_at')->where(fn (Builder $q) => $q->whereNotNull('answered_at')->orWhereNull('abuse_reported_at'))
            ->where('consented_at', '>=', self::debut(1))->toBase()
            ->selectRaw('count(*) filter (where consented_at >= ?) as recues, count(answered_at) filter (where consented_at >= ?) as repondues', [$semaine, $semaine])
            ->selectRaw('count(*) filter (where consented_at < ?) as avant_recues, count(answered_at) filter (where consented_at < ?) as avant_repondues', [$semaine, $semaine])->first();

        return ['recues' => (int) $lu?->recues, 'repondues' => (int) $lu?->repondues, 'avant_recues' => (int) $lu?->avant_recues, 'avant_repondues' => (int) $lu?->avant_repondues,
            'ecoles' => $this->listes->compter('questions')];
    }

    /** @return array{acceptes:int, nouveaux:int, connus:int, avant:int} */
    private function releves(): array
    {
        $semaine = self::debut();
        $lu = self::acceptes(self::debut(1))->toBase()
            ->selectRaw("count(*) filter (where accepte_le >= ? and geste <> 'rattacher') as nouveaux, count(*) filter (where accepte_le >= ? and geste = 'rattacher') as connus, count(*) filter (where accepte_le < ?) as avant", [$semaine, $semaine, $semaine])->first();

        return ['acceptes' => (int) $lu?->nouveaux + (int) $lu?->connus, 'nouveaux' => (int) $lu?->nouveaux, 'connus' => (int) $lu?->connus, 'avant' => (int) $lu?->avant];
    }
}
