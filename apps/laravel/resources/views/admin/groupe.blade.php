<x-mise-en-page :titre="$titre">
    <p class="indication">{{ $intro }}</p>
    <div class="places">
        @foreach ($places as $place)
            <x-ui.place :href="$place['url']" :nom="$place['nom']" :detail="$place['detail']"/>
        @endforeach
    </div>
</x-mise-en-page>
