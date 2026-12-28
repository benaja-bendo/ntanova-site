@props(['type'])
{{-- Le genre d’établissement d’un coup d’œil : école, supérieur ou formation à un métier. Les niveaux sont écrits à côté. --}}
<span class="embleme" data-embleme="{{ $type }}" aria-hidden="true">
    <svg viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
        @switch($type)
            @case('superieur') <path fill="#f4b734" stroke="none" d="M9 17h22v9q-11 7-22 0Z"/><path d="m3 14 17-8 17 8-17 8zM9 17v9q11 7 22 0v-9M5 16v10l-2 4h4l-2-4"/> @break
            @case('metier') <path fill="#f5ba40" stroke="none" d="m12 6 6 1-3 15-6-2Z"/><path d="M20 33q-6-5-16-5V15q9 0 16 6 7-6 16-6v13q-9 0-16 5Zm0-12v12M9 15l4-11 5 2-4 11m14-4-1-8 5 4-2 5"/> @break
            @default <path fill="#f3b838" d="M6 17 20 5l14 12H6Z"/><path d="M5 18 20 6l15 12M9 17v15h22V17M6 32h28M20 6V2h7M17 31v-9h6v9M13 21v4m14-4v4"/>
        @endswitch
    </svg>
</span>
