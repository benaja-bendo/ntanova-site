@use('App\Actions\Dialogue\TraiterQuestion')
@use('App\Models\SchoolEnquiry')
@props(['ancre', 'envoi' => null, 'cible' => null, 'sansReponse' => 0, 'bloque' => false, 'erreur' => null, 'sujet' => null, 'texte' => '', 'clos' => null])
{{-- La seule façon d'écrire : un motif et un texte. La suite d'une réponse et la nouvelle question partent d'ici. --}}
@php
    $motifs = $envoi ? SchoolEnquiry::SUJETS : ($cible ? [$cible->topic => SchoolEnquiry::SUJETS[$cible->topic]] : []);
    $pleine = ! $cible && $sansReponse >= TraiterQuestion::MAX_SANS_REPONSE;
    $choisi = $sujet ?? $cible?->topic ?? $ancre->topic;
@endphp
<div class="conv-pied">
    @if ($clos !== null)
        <p class="conv-clos"><x-public.icone nom="acces"/><strong>Conversation close</strong> <span>{{ $clos }}</span></p>
    @endif
    @if ($bloque)
        <p class="conv-ferme">L’envoi de nouveaux messages est actuellement suspendu sur votre compte.</p>
    @elseif ($motifs === [])
        <p class="conv-ferme">Cette école ne reçoit plus de messages pour le moment.</p>
    @elseif ($pleine && ! $erreur)
        <p class="conv-ferme">{{ TraiterQuestion::MAX_SANS_REPONSE }} questions attendent déjà une réponse. Vous pourrez écrire de nouveau quand l’école aura répondu.</p>
    @else
        {{-- Close, la conversation ne tend pas la plume : il faut vouloir la reprendre. --}}
        @if ($clos !== null)
            <details class="conv-rouvrir" @if ($erreur) open @endif>
                <summary><x-public.icone nom="crayon"/>Écrire de nouveau</summary>
        @endif
        <form method="post" action="{{ route('dialogue.message', $ancre) }}" class="conv-saisie" autocomplete="off" data-connecte data-sans-mention>
            @csrf
            @if ($envoi)<input type="hidden" name="envoi" value="{{ $envoi }}">@endif
            <p class="conv-choix">
                <label for="sujet">Motif</label>
                <select id="sujet" name="sujet">
                    @foreach ($motifs as $cle => $libelle)
                        <option value="{{ $cle }}" @selected($choisi === $cle)>{{ $libelle }}</option>
                    @endforeach
                </select>
            </p>
            <label for="message" class="sr-only">Votre message</label>
            <textarea id="message" name="message" rows="1" required maxlength="800" placeholder="Écrivez votre message" aria-describedby="aide-message erreur-message"
                @if ($erreur) aria-invalid="true" @endif>{{ $texte }}</textarea>
            <button type="submit"><x-public.icone nom="fleche"/><span>Envoyer</span></button>
            <div id="erreur-message">
                @if ($erreur)<p class="erreur" role="alert">{{ $erreur }}</p>@endif
            </div>
            <p id="aide-message" class="conv-aide">Votre nom n’est pas joint. N’écrivez pas celui d’un enfant.</p>
        </form>
        @if ($clos !== null)
            </details>
        @endif
    @endif
</div>
