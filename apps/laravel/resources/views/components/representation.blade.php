@props(['item'])
<h3>{{ $item->campus->institution?->name ?? 'École indisponible' }} · {{ $item->campus->displayName() }}</h3>
<p>@if ($item->campus->label){{ $item->campus->city }} {{ $item->campus->district }} · @endif{{ $item->role->libelle() }}</p>
<p class="contexte">{{ $item::ETATS[$item->status] }}</p>
@foreach ($item->dialogue as $msg)
    <p><strong>{{ $msg['auteur'] === 'NTanova' ? 'NTanova' : 'Vous' }}</strong> · {{ $msg['texte'] }}</p>
@endforeach
