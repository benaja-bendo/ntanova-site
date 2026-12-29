@props(['invitation', 'annuler', 'renvoyer', 'admin' => false, 'replier' => false])
@php
    $etat = $invitation->effectiveStatus();
@endphp
<li>
    <strong>{{ $invitation->destinataire() }}</strong><br>
    {{ $invitation->libelle() }} · {{ $invitation->campus ? $invitation->institution->name.' · '.$invitation->campus->nomEtVille() : $invitation->institution->nomEtLieux().' · toute l’école' }}<br>
    {{ $etat->libelle() }}@if ($etat === \App\Enums\StatutInvitation::EnAttente), jusqu’au {{ $invitation->expires_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}@endif

    @if ($etat === \App\Enums\StatutInvitation::EnAttente)
        @php($reprise = old('formulaire') === 'annuler-'.$invitation->id)
        <details @if (! $replier || $reprise) open @endif>
            <summary>Renvoyer ou annuler<span class="sr-only"> · {{ $invitation->destinataire() }}</span></summary>
            <form method="POST" action="{{ $renvoyer }}">
                @csrf
                @if ($admin)
                    <label><input type="checkbox" name="prolonger" value="1"> Repousser la date limite de 14 jours</label>
                @endif
                <button type="submit">Renvoyer le courrier</button>
            </form>
            <form method="POST" action="{{ $annuler }}" @if ($reprise) id="saisie" data-non-envoye @endif>
                @csrf
                <input type="hidden" name="formulaire" value="annuler-{{ $invitation->id }}">
                @if ($reprise)<x-erreur champ="invitation"/>@endif
                <x-ui.champ nom="motif" id="motif-{{ $invitation->id }}" libelle="Motif de l’annulation" minlength="3" maxlength="500" required :fautif="$reprise" :value="$reprise ? old('motif') : ''"/>
                <x-ui.bouton second>Annuler l’invitation</x-ui.bouton>
            </form>
        </details>
    @endif
</li>
