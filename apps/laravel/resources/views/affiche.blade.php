<!DOCTYPE html>
<html lang="fr"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Affiche · {{ $site->institution->name }} · NTanova</title>
<meta name="robots" content="noindex">
<style>@page {size:A4;margin:14mm}body{font:1.35rem/1.45 system-ui;color:#104d3b;text-align:center;overflow-wrap:anywhere}main{border:3px solid;padding:5%;border-radius:1rem}img{width:min(100%,90mm)}h1{font-size:clamp(2.25rem,9vw,4rem);line-height:1.1;margin:.4em 0;text-wrap:balance}a{color:inherit}.adresse{font-size:clamp(1.25rem,5vw,2rem);font-weight:700}button{font:inherit;min-height:44px;padding:.5rem 2rem;margin-bottom:1rem;border:2px solid;border-radius:.6rem;background:#fff;color:inherit;cursor:pointer}@media print{button{display:none}body{margin:0}main{break-inside:avoid}h1{font-size:48pt}h1.long{font-size:32pt}h1.tres-long{font-size:24pt}.adresse{font-size:22pt}}</style>
@vite('resources/js/affiche.js')
</head><body>
<button type="button" data-imprimer hidden>Imprimer</button>
<main>
<strong>NTanova</strong>
<h1 @class(['long' => mb_strlen($site->institution->name) > 35, 'tres-long' => mb_strlen($site->institution->name) > 70])>{{ $site->institution->name }}</h1>
<p>{{ implode(' · ',array_filter([$site->label,$site->district,$site->city])) }}</p>
<p>Retrouvez notre école en scannant ce code</p>
<img src="/partage/qr/{{ $site->public_number }}.svg" alt="Code QR vers la page de l’établissement">
<p class="adresse"><a href="{{ $lien }}">{{ preg_replace('#^https?://|/$#', '', $lien) }}</a></p>
</main></body></html>
