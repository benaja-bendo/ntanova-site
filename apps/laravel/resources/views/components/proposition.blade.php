@props(['item'])
<p><strong>{{ $item::libelle($item->shifts) }}</strong><br>
    {{ $item::ETATS[$item->status] }} · {{ $item->created_at->timezone('Africa/Brazzaville')->format('d/m/Y à H:i') }}
</p>
@foreach ($item->dialogue as $message)
    <p class="attention"><strong>{{ ['preciser'=>'Question de NTanova', 'repondre'=>'Réponse de l’école', 'refuser'=>'Motif du refus'][$message['geste']] }}</strong><br>{{ $message['texte'] }}</p>
@endforeach
