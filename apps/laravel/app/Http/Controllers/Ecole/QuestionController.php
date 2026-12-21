<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Dialogue\TraiterQuestion;
use App\Enums\RoleEcole;
use App\Http\Controllers\Controller;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

class QuestionController extends Controller
{
    public function index(Request $request, string $mandat): View
    {
        $direction = $this->direction($request, $mandat);
        $messages = SchoolEnquiry::query()->pourDirection($direction)
            ->select(['id', 'destination', 'topic', 'consented_at', 'answered_at'])
            ->orderByRaw('answered_at is not null')->orderByDesc('id')->paginate(15);

        return view('dialogue.direction', ['mandat' => $direction, 'messages' => $messages]);
    }

    public function lire(Request $request, string $mandat, string $id): View
    {
        $direction = $this->direction($request, $mandat);
        $message = SchoolEnquiry::query()->pourDirection($direction)->findOrFail($id);

        return view('dialogue.question', ['mandat' => $direction, 'message' => $message]);
    }

    public function repondre(Request $request, string $mandat, string $id, TraiterQuestion $action): Response|RedirectResponse
    {
        $validation = Validator::make($request->post(), ['reponse' => 'required|string|max:1200'], [
            'reponse.required' => 'Écrivez votre réponse.',
            'reponse.max' => 'Votre réponse peut contenir 1 200 caractères au maximum.',
        ]);
        if ($validation->fails()) {
            $direction = $this->direction($request, $mandat);
            $message = SchoolEnquiry::query()->pourDirection($direction)->findOrFail($id);

            return response()->view('dialogue.question', [
                'mandat' => $direction, 'message' => $message, 'erreur' => $validation->errors()->first('reponse'),
                'reponse' => is_string($request->post('reponse')) ? $request->post('reponse') : '',
            ], 422);
        }

        $action->repondre($request->user(), $mandat, $id, $validation->validated()['reponse']);

        return to_route('ecole.dialogue.lire', [$mandat, $id])->with('status', 'Réponse envoyée dans le compte du visiteur.');
    }

    private function direction(Request $request, string $mandat): SchoolMembership
    {
        return SchoolMembership::query()->disponibles($request->user())->where('role', RoleEcole::Directeur)
            ->with(['institution', 'campus'])->findOrFail($mandat);
    }
}
