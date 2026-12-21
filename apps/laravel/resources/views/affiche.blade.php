<!DOCTYPE html>
<html lang="fr"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Affiche · {{ $site->institution->name }} · NTanova</title>
<meta name="robots" content="noindex">
<style>@page {size:A4;margin:16mm}body{font:1.35rem/1.45 system-ui;color:#104d3b;text-align:center;overflow-wrap:anywhere}main{border:3px solid;padding:5%;border-radius:1rem}img{width:min(100%,100mm)}h1{font-size:clamp(2rem,6vw,3rem)}a{color:inherit}</style>
</head><body><main>
<strong>NTanova</strong>
<h1>{{ $site->institution->name }}</h1>
<p>{{ implode(' · ',array_filter([$site->label,$site->district,$site->city])) }}</p>
<p>Retrouvez notre école en scannant ce code</p>
<img src="/partage/qr/{{ $site->public_number }}.svg" alt="Code QR vers la fiche de l’établissement">
<p><a href="{{ $lien }}">{{ $lien }}</a></p>
</main></body></html>
