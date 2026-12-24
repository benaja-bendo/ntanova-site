@props(['ton' => 'attention'])
{{-- Une phrase à lire maintenant. Tons : succes (c'est fait), attention (à savoir avant d'agir). Une faute de saisie passe par `x-erreur`. --}}
<p {{ $attributes->class([$ton === 'succes' ? 'statut' : 'attention']) }}>{{ $slot }}</p>
