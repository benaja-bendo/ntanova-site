@props(['item'])
<h3>{{ $item->campus->institution?->name ?? 'École indisponible' }} · {{ $item->campus->displayName() }}</h3>
<p>{{ $item->campus->city }} {{ $item->campus->district }} · {{ $item->role->libelle() }}</p>
<p class="contexte">{{ $item::ETATS[$item->status] }}</p>
@foreach ($item->dialogue as $msg)
    <p><strong>{{ $msg['auteur'] }}</strong> · {{ $msg['texte'] }}</p>
@endforeach
