User-agent: *
@if($ouvert)
Allow: /

Sitemap: {{ $plan }}
@else
Disallow: /
@endif
