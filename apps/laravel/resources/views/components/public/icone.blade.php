@props(['nom'])
{{-- Tracés en contour, d’après les pictogrammes Lucide (ISC) et Tabler (MIT). --}}
<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
    stroke-linejoin="round" stroke-linecap="round" aria-hidden="true" focusable="false">
    @switch($nom)
        @case('compte') <circle cx="12" cy="8" r="4"/><path d="M4 21v-2a5 5 0 0 1 5-5h6a5 5 0 0 1 5 5v2"/> @break
        @case('menu') <path d="M3 5h18M3 12h18M3 19h18"/> @break
        @case('lieu') <path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.7"/> @break
        @case('carte') <path d="m3 5 6-3 6 3 6-3v17l-6 3-6-3-6 3zM9 2v17m6-14v17"/> @break
        @case('liste') <path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/> @break
        @case('recherche') <circle cx="10.5" cy="10.5" r="7.5"/><path d="m16 16 5 5"/> @break
        @case('fleche') <path d="M4 12h16m-7-7 7 7-7 7"/> @break
        @case('haut') <path d="M12 20V4m-7 7 7-7 7 7"/> @break
        @case('retour') <path d="M20 12H4m7-7-7 7 7 7"/> @break
        @case('partager') <circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.6 10.5 6.8-4m-6.8 7 6.8 4"/> @break
        @case('telephone') <path d="M22 17v3a2 2 0 0 1-2.2 2C10 21 3 14 2 4.2A2 2 0 0 1 4 2h3a2 2 0 0 1 2 1.7l.7 3a2 2 0 0 1-.5 2l-1.6 1.6a16 16 0 0 0 6.1 6.1l1.6-1.6a2 2 0 0 1 2-.5l3 .7a2 2 0 0 1 1.7 2Z"/> @break
        @case('horloge') <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/> @break
        @case('ecole') <path d="m2 9 10-5 10 5-10 5L2 9zm4 2v6q6 5 12 0v-6m4-2v7"/> @break
        @case('filtre') <path d="M4 7h6m4 0h6M4 17h10m4 0h2"/><circle cx="12" cy="7" r="2"/><circle cx="16" cy="17" r="2"/> @break
        @case('coche') <path d="m5 12 5 5 9-10"/> @break
        @case('oeil') <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/> @break
        @case('accueil') <path d="m3 11 9-8 9 8v9a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1z"/> @break
        @case('message') <rect x="2" y="5" width="20" height="14" rx="3"/><path d="m3 7 9 6 9-6"/> @break
        @case('cle') <circle cx="16" cy="8" r="5.5"/><path d="m12 12-9 9m2-2 2 2m1-5 2 2"/> @break
        @case('bouclier') <path d="M12 2c2.5 2 5 3 9 3v6c0 5-4 9-9 11-5-2-9-6-9-11V5c4 0 6-1 9-3Z"/><path d="m8 11 3 3 5-5"/> @break
        @case('appareils') <rect x="15" y="9" width="7" height="13" rx="1.5"/><path d="M12 16H4q-2 0-2-2V5q0-2 2-2h14q2 0 2 2v1M5 20h6m-3 0v-4"/> @break
        @case('acces') <rect x="4" y="10" width="16" height="12" rx="2"/><path d="M8 10V6a4 4 0 0 1 8 0v4"/> @break
        @case('trafic') <path d="M4 20V9m8 11V3m8 17v-6"/> @break
        @case('equipe') <circle cx="9" cy="8" r="4"/><path d="M2 21v-1a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v1M16 4.2a4 4 0 0 1 0 7.6M22 21v-1a5 5 0 0 0-3.5-4.7"/> @break
        @case('crayon') <path d="m3 21 5-1L22 6l-4-4L4 16ZM15 5l4 4"/> @break
        @case('alerte') <path d="M12 3 2 21h20ZM12 10v4m0 3v.2"/> @break
        @case('chevron') <path d="m9 5 7 7-7 7"/> @break
        @case('options') <path stroke-width="3" d="M5 12h.1M12 12h.1M19 12h.1"/> @break
        @case('fermer') <path d="m6 6 12 12M6 18 18 6"/> @break
        @case('soir') <path d="M20 15A9 9 0 0 1 9 4a9 9 0 1 0 11 11Z"/> @break
        @case('position') <circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="2"/><path d="M12 1v5m0 12v5M1 12h5m12 0h5"/> @break
        @case('batiment') <path d="M2 21h20M6 21V7l6-4 6 4v14M6 10l-4 2v9m16-11 4 2v9M10 21v-6h4v6M12 9v1"/> @break
        @case('livre') <path d="M12 6q-5-3-10-2v15q5-1 10 2 5-3 10-2V4q-5-1-10 2v15"/> @break
        @case('relancer') <path d="M4 10a8 8 0 1 1 1 7M4 10V4m0 6h6"/> @break
        @case('photos') <rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/> @break
        @case('agrandir') <path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/> @break
        @case('de') <rect x="3" y="3" width="18" height="18" rx="4"/><path stroke-width="3" d="M8 8h.1M16 8h.1M12 12h.1M8 16h.1M16 16h.1"/> @break
    @endswitch
</svg>
