@use('App\Actions\Messages\MotsDesMessages')
@use('App\Actions\Messages\Traiter')
{{-- Ce qui sert moins souvent. Chaque geste a son propre formulaire : une touche Entrée n'en joue jamais un autre. --}}
@php
    $lier = $ouvert && $message->kind !== 'contact' && $etape !== 'confirmer' && ! $fixe && $faits->isEmpty();
    $vers = $ouvert && ! $message->decision && ! isset($message->handling['removal']['outcome']) ? Traiter::REORIENTATIONS[$message->kind] ?? [] : [];
    $vers = array_filter($vers, fn (string $nature): bool => $nature !== 'retrait' || $message->reply_channel !== 'non');
    $bouton = fn (string $geste, string $texte, array $champs = []) => compact('geste', 'texte', 'champs');
    $seuls = array_filter([
        $message->state === 'indesirable' ? $bouton('restaurer', 'Ce message n’est pas indésirable') : null,
        $message->state === 'close' ? $bouton('rouvrir', 'Rouvrir ce message') : null,
        $message->state === 'en_attente' ? $bouton('reprendre', 'Reprendre ce message') : null,
        $ouvert ? $bouton('attendre', 'Mettre en attente') : null,
        $ouvert && $message->kind === 'contact' ? $bouton('classer', 'C’est un message indésirable', ['decision' => 'indesirable']) : null,
        $message->notice_error && ! $message->notified_at && ! in_array($message->state, ['indesirable', 'close'], true) ? $bouton('relancer', 'Renvoyer l’e-mail d’alerte') : null,
        // Une école en brouillon n'a pas de numéro à corriger : la détacher est un geste à part.
        $ouvert && $message->kind === 'absente' && $site && ! $site->public_number ? $bouton('rattacher', 'Ce n’est pas la bonne école : la détacher') : null,
    ]);
@endphp
@if ($lier && ! ($site && ! $site->public_number))
    @php($ici = $repris === 'rattacher')
    <details class="detail-fiche" @if ($ici || (! $site && $message->kind !== 'absente')) open @endif>
        <summary>{{ $site ? 'Ce n’est pas la bonne école' : 'Dire de quelle école il s’agit' }}</summary>
        <form method="post" action="{{ $agir }}" @if ($ici) id="saisie" data-non-envoye @endif>
            @csrf
            <input type="hidden" name="version" value="{{ $message->row_version }}">
            <input type="hidden" name="formulaire" value="rattacher">
            <x-ui.champ nom="numero" libelle="Numéro de l’école" aide="Les six chiffres à la fin de l’adresse de sa page. Laisse vide si aucune école ne convient." inputmode="numeric" maxlength="6" autocomplete="off" value="{{ $ici ? old('numero') : $site?->public_number }}"/>
            <x-ui.bouton name="geste" value="rattacher" second>Enregistrer l’école</x-ui.bouton>
        </form>
    </details>
@endif
@if ($vers)
    <details class="detail-fiche">
        <summary>Ce message parle d’autre chose</summary>
        <p>Il continuera dans un nouveau message, avec le même contenu.</p>
        @foreach ($vers as $nature)
            <form method="post" action="{{ $agir }}">
                @csrf
                <input type="hidden" name="version" value="{{ $message->row_version }}">
                <input type="hidden" name="vers" value="{{ $nature }}">
                <x-ui.bouton name="geste" value="reorienter" second>{{ MotsDesMessages::NATURES[$nature] }}</x-ui.bouton>
            </form>
        @endforeach
    </details>
@endif
<div class="actions gestes-message">
    @foreach ($seuls as $seul)
        <form method="post" action="{{ $agir }}">
            @csrf
            <input type="hidden" name="version" value="{{ $message->row_version }}">
            @foreach ($seul['champs'] as $nom => $valeur)<input type="hidden" name="{{ $nom }}" value="{{ $valeur }}">@endforeach
            <x-ui.bouton name="geste" :value="$seul['geste']" second>{{ $seul['texte'] }}</x-ui.bouton>
        </form>
    @endforeach
</div>
