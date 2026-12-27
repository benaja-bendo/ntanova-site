@use('App\Enums\Publication')
@use('App\Models\SchoolMembership')
@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
@props(['item'])
@php
    $invitation = $item->invitation;
    $acces = $invitation?->membership;
    $actif = $acces?->etatLisible() === 'Actif';
    // Le rôle peut être actif et l'espace de l'école suspendu : la même règle que la porte d'entrée.
    $ouvert = $actif && SchoolMembership::query()->disponibles($acces->user)->whereKey($acces->id)->exists();
    // Une démarche close n'a plus de chemin : elle dit seulement comment elle s'est terminée.
    $etape = match (true) {
        in_array($item->status, $item::OUVERTES, true) => 2,
        (bool) $invitation?->isPending() => 3,
        $ouvert => 4,
        default => null,
    };
    $etapes = [
        1 => ['Votre demande est envoyée', 'Le '.Enseignement::date($item->created_at->copy()->timezone('Africa/Brazzaville')).'.'],
        2 => ['NTanova vérifie votre fonction', $item->status === 'precision' ? 'NTanova attend votre réponse, juste en dessous.' : 'Par un appel ou une visite à l’école. Vous n’avez rien à faire.'],
        3 => ['Vous acceptez l’invitation', 'Elle arrive par courriel et dans Mon compte.'],
        4 => ['Vous ouvrez la page de l’école', 'Votre accès commence à ce moment-là, pas avant.'],
    ];
@endphp
@if ($etape)
    <p><strong>Étape {{ $etape }} sur 4</strong></p>
    <ol class="etapes-demande">
        @foreach ($etapes as $rang => [$nom, $detail])
            <li @class(['faite' => $rang < $etape]) @if ($rang === $etape) aria-current="step" @endif>
                <strong>{{ $nom }}</strong>@if ($rang < $etape)<span>Fait</span>@endif
                @if ($rang >= $etape)<span>{{ $rang === 4 && $ouvert ? 'Votre accès est ouvert.' : $detail }}</span>@endif
            </li>
        @endforeach
    </ol>
@endif
@if ($ouvert)
    <x-ui.bouton href="{{ AdressesEcole::espace($acces) }}">Ouvrir mon école</x-ui.bouton>
@elseif ($invitation?->isPending())
    <x-ui.bouton href="{{ route('mon-compte') }}#invitations">Voir mon invitation</x-ui.bouton>
@elseif ($actif)
    <p>L’espace de cette école est fermé pour le moment. Votre rôle est gardé. <a href="{{ route('aide.index') }}">Demander de l’aide</a></p>
@elseif ($acces)
    <p>Accès · {{ $acces->etatLisible() }}. Cette demande ne vous ouvre plus cette école.</p>
@elseif ($invitation)
    <p>Invitation · {{ $invitation->effectiveStatus()->libelle() }}. Aucun accès n’a été ouvert par cette demande.</p>
@endif
@if (! $etape && ! $actif && ! $acces?->starts_at?->isFuture() && $item->campus->publication === Publication::Publiee && $item->campus->public_number && $item->campus->institution && ! $item->campus->trashed())
    <p><a class="lien-compte" href="{{ route('representation.index', ['numero' => $item->campus->public_number]) }}">Refaire une demande pour cette école</a></p>
@endif
